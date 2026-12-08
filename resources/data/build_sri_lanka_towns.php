<?php

// Rebuilds sri_lanka_towns.php (see TownDistricts). Download the sources first:
//   https://download.geonames.org/export/zip/LK.zip (unzip: LK.txt)
//   https://github.com/madurapa/sri-lanka-provinces-districts-cities (cities.sql, districts.sql)
// Usage: php build.php <geonames LK.txt> <cities.sql> <districts.sql> <out.php>
[$_, $geo, $citiesSql, $districtsSql, $out] = $argv;
$key = fn (string $s): string => trim((string) preg_replace('/[^A-Z]+/', ' ', strtoupper($s)));
$districtOf = function (string $s) use ($key): string {
    $d = $key($s);
    return ['MONERAGALA' => 'MONARAGALA'][$d] ?? $d;
};
$valid = ['AMPARA','ANURADHAPURA','BADULLA','BATTICALOA','COLOMBO','GALLE','GAMPAHA','HAMBANTOTA','JAFFNA','KALUTARA','KANDY','KEGALLE','KILINOCHCHI','KURUNEGALA','MANNAR','MATALE','MATARA','MONARAGALA','MULLAITIVU','NUWARA ELIYA','POLONNARUWA','PUTTALAM','RATNAPURA','TRINCOMALEE','VAVUNIYA'];
$src = ['geo' => [], 'city' => []]; // source => town => [district => true]
$add = function (string $s, string $town, string $district) use (&$src, $key, $valid): void {
    $t = $key($town);
    if ($t === '' || !in_array($district, $valid, true)) { return; }
    $src[$s][$t][$district] = true;
};
foreach (file($geo, FILE_IGNORE_NEW_LINES) as $line) {
    $f = explode("\t", $line);
    $add('geo', $f[2], $districtOf($f[5]));
}
preg_match_all("/^\((\d+), \d+, '([^']*)'/m", file_get_contents($districtsSql), $dm, PREG_SET_ORDER);
$districts = [];
foreach ($dm as $m) { $districts[(int) $m[1]] = $districtOf($m[2]); }
preg_match_all("/^\(\d+, (\d+), '((?:[^'\\\\]|\\\\.)*)', '(?:[^'\\\\]|\\\\.)*', '(?:[^'\\\\]|\\\\.)*', (NULL|'((?:[^'\\\\]|\\\\.)*)')/m", file_get_contents($citiesSql), $cm, PREG_SET_ORDER);
foreach ($cm as $m) {
    $d = $districts[(int) $m[1]];
    $add('city', stripslashes($m[2]), $d);
    if (($m[4] ?? '') !== '') { $add('city', stripslashes($m[4]), $d); }
}
$confirmed = []; $likely = [];
$all = array_unique(array_merge(array_keys($src['geo']), array_keys($src['city'])));
sort($all);
foreach ($all as $t) {
    $g = array_keys($src['geo'][$t] ?? []);
    $c = array_keys($src['city'][$t] ?? []);
    if (count($g) === 1 && $g === $c) {
        $confirmed[$t] = $g[0];           // both sources, one district, agreeing
    } elseif (count($g) === 1) {
        $likely[$t] = $g[0];              // postal data preferred when the sources differ
    } elseif ($g === [] && count($c) === 1) {
        $likely[$t] = $c[0];
    }                                      // several districts in one source: no answer
}
// Sri Lanka Post (https://slpost.gov.lk/information/postcodes/) names these as places in more than one district
foreach (['KOTTAWA'] as $t) { unset($confirmed[$t], $likely[$t]); }
foreach ($valid as $d) { $confirmed[$d] = $d; unset($likely[$d]); }
ksort($confirmed); ksort($likely);
$php = "<?php\n\n// Generated: Sri Lankan towns and the district each is in. Do not edit by hand.\n"
    . "// Sources:\n"
    . "//  - GeoNames postal codes for LK (https://download.geonames.org/export/zip/LK.zip), CC BY 4.0, www.geonames.org\n"
    . "//  - sri-lanka-provinces-districts-cities by madurapa (https://github.com/madurapa/sri-lanka-provinces-districts-cities), MIT\n"
    . "//  - Sri Lanka Post postcodes page, for names it lists in more than one district (Kottawa)\n"
    . "// 'confirmed': both sources give the same single district. 'likely': only one source knows the town,\n"
    . "// or the sources differ (the postal data is preferred). Names found in several districts are left out.\n\n"
    . "return " . var_export(['confirmed' => $confirmed, 'likely' => $likely], true) . ";\n";
file_put_contents($out, $php);
fwrite(STDERR, count($confirmed) . " confirmed, " . count($likely) . " likely\n");
