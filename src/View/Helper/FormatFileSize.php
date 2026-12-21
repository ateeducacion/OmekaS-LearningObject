<?php
declare(strict_types=1);

namespace LearningObjectAdapter\View\Helper;

use Laminas\View\Helper\AbstractHelper;

/**
 * Format a byte count with a binary unit, such as "1.50 MB".
 */
class FormatFileSize extends AbstractHelper
{
    private const UNITS = ['GB' => 1073741824, 'MB' => 1048576, 'KB' => 1024];

    public function __invoke($bytes): string
    {
        $bytes = max(0, (int) $bytes);
        foreach (self::UNITS as $unit => $size) {
            if ($bytes >= $size) {
                return number_format($bytes / $size, 2) . ' ' . $unit;
            }
        }
        return $bytes === 1 ? '1 byte' : $bytes . ' bytes';
    }
}
