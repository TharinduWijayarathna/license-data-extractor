<?php

declare(strict_types=1);

namespace App\Service;

use RuntimeException;

/**
 * The document itself cannot be read (unsupported type, no text, PDF that
 * cannot be rendered). Retrying will not help, so the queue fails it at once.
 */
final class UnreadableDocumentException extends RuntimeException
{
}
