<?php

declare(strict_types=1);

namespace Sheetfold;

/**
 * Thrown when the input exists but is not an xlsx/xlsm container (xls, xlsb, ods, HTML/RTF/CSV
 * renamed to .xls, ...). `$format` holds what the file really is.
 */
final class UnsupportedFormatException extends SheetfoldException
{
    public function __construct(string $message, public readonly string $format)
    {
        parent::__construct($message);
    }
}
