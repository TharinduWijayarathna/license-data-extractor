<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Reads the facts a licence states in fixed wording straight from the
 * document text, overriding the model's answer for them. Small local models
 * read names well but guess at exclusions, dates and districts, and slip when
 * copying long addresses; these rules do not guess. Districts come from the
 * town lists in TownDistricts.
 *
 * Applied to the text of one licence at a time: the whole document when it
 * holds one licence, else its part from sections().
 */
final class LicenceTextFacts
{
    private const DATE = '(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})';

    /** @var array<string,string> Exclusion code => pattern matched after "EXCLUDING" */
    private const EXCLUSION_PATTERNS = [
        'CP' => '/CELLULAR|MOBILE\s+PHONE|CELL\s*PHONE/',
        'SAT' => '/SATELLITE/',
        'GPSVT' => '/\bGPS\b|VEHICLE\s+TRACKING/',
        'RCT' => '/REMOTE\s+CONTROL|\bTOYS?\b/',
    ];

    /**
     * @param array<string,mixed> $record Raw record from the model
     * @return array<string,mixed>
     */
    public static function apply(array $record, string $text): array
    {
        $printed = self::addresses($text);
        $text = strtoupper($text);

        if (preg_match('/\b(ATTACHED|ANNEXED|ENCLOSED)\s+HEREWITH\b|\bSEE\s+(THE\s+)?(ATTACHED|ANNEX)/', $text)) {
            $record['Warnings'][] = 'The licence says more premises are listed in an attachment; add them by hand';
        }

        $effective = self::effectiveDate($text);
        if ($effective !== null) {
            $record['EffectiveDate'] = $effective;
        }

        $scope = self::scope($text);
        if ($scope !== null) {
            $parts = preg_split('/\bEXCLUDING\b/', $scope, 2);
            $covered = $parts[0] ?? $scope;
            $record['Wired'] = preg_match('/\bWIRED\b/', $covered) === 1;
            $record['Wireless'] = preg_match('/\bWIRELESS\b/', $covered) === 1;
            $record['Exclusions'] = self::exclusions($parts[1] ?? '');
        }

        if (is_array($record['Addresses'] ?? null)) {
            $record['Addresses'] = self::dropAddedNumbering(
                self::snapAddresses($record['Addresses'], $printed),
                $text
            );

            $listed = count(array_filter($printed, function (string $line): bool {
                return str_contains($line, ',');
            }));
            if ($listed > 0 && $listed !== count($record['Addresses'])) {
                $record['Warnings'][] = sprintf(
                    'The licence seems to list %d premises but %d address(es) were read; check the addresses',
                    $listed,
                    count($record['Addresses'])
                );
            }
        }

        $addresses = $record['Addresses'] ?? null;
        if (is_array($addresses)) {
            $found = self::districtsOf($addresses);
            if ($found !== null) {
                $record['Districts'] = $found['districts'];
                $record['DistrictsVerified'] = $found['confirmed'];
                if (!$found['confirmed']) {
                    $record['DistrictsSource'] = 'towns';
                }
            }
        }

        return $record;
    }

    /**
     * Split a document holding several licences into one part per licence:
     * each starts at a line that begins with a licence number (0881/26/R).
     * Text before the first number joins the first part.
     *
     * @return list<string>
     */
    public static function sections(string $text): array
    {
        $sections = [];
        $current = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (preg_match('/^\s*\d{3,4}\s*\/\s*\d{2}\s*\/\s*[A-Z]\b/i', $line) && self::hasContent($current)) {
                $sections[] = implode("\n", $current);
                $current = [];
            }
            $current[] = $line;
        }
        if (self::hasContent($current)) {
            $sections[] = implode("\n", $current);
        }

        return count($sections) > 1 && !preg_match('/^\s*\d{3,4}\s*\//', $sections[0])
            ? array_merge([$sections[0] . "\n" . $sections[1]], array_slice($sections, 2))
            : $sections;
    }

    /**
     * The labelled effective date, else the first of several dates (the form
     * prints the effective date near the top and the issue date at the end).
     * A lone unlabelled date may be the issue date, so it is left to the model.
     */
    public static function effectiveDate(string $text): ?string
    {
        if (preg_match('/EFFECTIVE\s+DATE\W*' . self::DATE . '/', $text, $m)) {
            return self::formatDate($m);
        }

        if (preg_match_all('/(?<![\d\/.-])' . self::DATE . '(?![\d\/.-])/', $text, $all, PREG_SET_ORDER) >= 2) {
            return self::formatDate($all[0]);
        }

        return null;
    }

    /**
     * The licensed-activities clause, e.g. "SALE, ... OF WIRED AND WIRELESS
     * COMMUNICATION APPARATUS ... EXCLUDING ... AT UNDER MENTIONED PREMISES.",
     * joined into one line even when it wraps (as it does in PDFs).
     */
    public static function scope(string $text): ?string
    {
        $lines = self::lines($text);
        $bounds = self::clauseBounds($lines);
        if ($bounds === null) {
            return null;
        }

        $clause = implode(' ', array_slice($lines, $bounds[0], $bounds[1] - $bounds[0] + 1));

        return (string) preg_replace('/\bAT\s+(THE\s+)?UNDER\s*MENTIONED\b.*$/is', '', $clause);
    }

    /**
     * First and last line of the activities clause: it holds the word
     * APPARATUS, may start a few lines earlier (activity words, back to the
     * effective date) and ends at "UNDER MENTIONED" / "PREMISES".
     *
     * @param list<string> $lines
     * @return array{0:int,1:int}|null
     */
    private static function clauseBounds(array $lines): ?array
    {
        $anchor = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/\bAPPARATUS\b/i', $line)) {
                $anchor = $i;
                break;
            }
        }
        if ($anchor === null) {
            return null;
        }

        $first = $anchor;
        while ($first > 0
            && !preg_match('/^\s*' . self::DATE . '\s*$|^\s*\d{3,4}\s*\//', $lines[$first - 1])
            && preg_match('/\b(IMPORT|SALE|OFFER|DEAL|DEMONSTRA\w*|TRANSFER|HIRE|LEASE|INSTALL|MAINTAIN|REPAIR|WIRED|WIRELESS)\b/i', $lines[$first - 1])) {
            $first--;
        }

        $last = $anchor;
        for ($i = $anchor, $max = min(count($lines) - 1, $anchor + 5); $i <= $max; $i++) {
            if (preg_match('/UNDER\s*MENTIONED|\bPREMISES\b/i', $lines[$i])) {
                $last = $i;
                break;
            }
        }

        return [$first, $last];
    }

    /**
     * @return list<string>
     */
    private static function lines(string $text): array
    {
        return preg_split('/\R/u', $text) ?: [];
    }

    /**
     * @return list<string> Codes in canonical order
     */
    public static function exclusions(string $excluded): array
    {
        $codes = [];
        foreach (self::EXCLUSION_PATTERNS as $code => $pattern) {
            if (preg_match($pattern, $excluded)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Remove a leading "1." the model put on an address when the document
     * does not print one there.
     *
     * @param array<mixed> $addresses
     * @return array<mixed>
     */
    public static function dropAddedNumbering(array $addresses, string $text): array
    {
        $flat = self::squash($text);

        foreach ($addresses as $i => $address) {
            if (!is_string($address) || !preg_match('/^\s*\d{1,2}\s*[.)]\s*(.+)$/s', $address, $m)) {
                continue;
            }
            if (!str_contains($flat, self::squash($address)) && str_contains($flat, self::squash($m[1]))) {
                $addresses[$i] = $m[1];
            }
        }

        return $addresses;
    }

    /**
     * The premises addresses as printed: the lines between the licensed-activities
     * clause and the closing date, one address per run of lines ending in a full stop.
     *
     * @return list<string>
     */
    public static function addresses(string $text): array
    {
        $lines = self::lines($text);
        $bounds = self::clauseBounds($lines);
        if ($bounds === null) {
            return [];
        }
        $start = $bounds[1] + 1;

        $addresses = [];
        $current = [];
        foreach (array_slice($lines, $start) as $line) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $line));
            if ($line === '') {
                continue;
            }
            if (preg_match('/^' . self::DATE . '$/', $line)) {
                break;
            }
            $current[] = $line;
            if (str_ends_with($line, '.')) {
                $addresses[] = implode(' ', $current);
                $current = [];
            }
        }
        if ($current !== []) {
            $addresses[] = implode(' ', $current);
        }

        return $addresses;
    }

    /**
     * Replace the model's addresses with the printed ones when both list the
     * same number of premises and each pair differs only by small slips
     * (a dropped letter, added numbering). When the model missed some, use
     * the printed list if it holds every address the model read and each
     * printed address ends in a known district or town. Otherwise keep the
     * model's.
     *
     * @param array<mixed> $addresses From the model
     * @param list<string> $printed From addresses()
     * @return array<mixed>
     */
    public static function snapAddresses(array $addresses, array $printed): array
    {
        $addresses = array_values($addresses);
        if ($printed === [] || count($addresses) > count($printed)) {
            return $addresses;
        }

        if (count($addresses) < count($printed)) {
            foreach ($addresses as $address) {
                $found = false;
                foreach ($printed as $line) {
                    $found = $found || (is_string($address) && self::similarity($address, $line) >= 0.8);
                }
                if (!$found) {
                    return $addresses;
                }
            }

            return self::districtsOf($printed) !== null ? $printed : $addresses;
        }

        foreach ($printed as $i => $line) {
            $address = $addresses[$i];
            if (!is_string($address) || self::similarity($address, $line) < 0.8) {
                return $addresses;
            }
        }

        return $printed;
    }

    /**
     * The district of each address from its last part ("..., MATARA.",
     * "..., COLOMBO 11.", "..., RAJAGIRIYA."), or null unless every address
     * resolves. Confirmed only when every district is a district name or a
     * town both town lists agree on.
     *
     * @param array<mixed> $addresses
     * @return array{districts:list<string>,confirmed:bool}|null
     */
    public static function districtsOf(array $addresses): ?array
    {
        $districts = [];
        $confirmed = true;
        foreach ($addresses as $address) {
            if (!is_string($address)) {
                return null;
            }
            $parts = explode(',', strtoupper($address));
            $town = trim((string) preg_replace('/[\s.]+/', ' ', (string) end($parts)));
            $town = LicenceNormalizer::districtName($town);
            if (in_array($town, LicenceNormalizer::DISTRICTS, true)) {
                $districts[] = $town;
                continue;
            }
            $found = TownDistricts::lookup($town);
            if ($found === null) {
                return null;
            }
            $districts[] = $found['district'];
            $confirmed = $confirmed && $found['confirmed'];
        }

        return $districts === [] ? null : ['districts' => $districts, 'confirmed' => $confirmed];
    }

    /**
     * 1.0 for the same characters (ignoring spaces and case), falling towards 0.
     */
    private static function similarity(string $a, string $b): float
    {
        $a = self::squash($a);
        $b = self::squash($b);
        $length = max(strlen($a), strlen($b));

        return $length === 0 ? 1.0 : 1 - levenshtein($a, $b) / $length;
    }

    /**
     * @param array<int|string,string> $m Regex match: day, month, year
     */
    private static function formatDate(array $m): ?string
    {
        $day = (int) $m[1];
        $month = (int) $m[2];
        $year = (int) $m[3];

        return checkdate($month, $day, $year) ? sprintf('%02d/%02d/%04d', $day, $month, $year) : null;
    }

    /**
     * @param list<string> $lines
     */
    private static function hasContent(array $lines): bool
    {
        return trim(implode('', $lines)) !== '';
    }

    /**
     * Upper case with all whitespace removed, so line breaks do not matter.
     */
    private static function squash(string $value): string
    {
        return (string) preg_replace('/\s+/u', '', strtoupper($value));
    }
}
