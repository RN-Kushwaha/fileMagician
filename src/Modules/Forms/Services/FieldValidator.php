<?php
declare(strict_types=1);

namespace FileMagician\Modules\Forms\Services;

use DateTimeImmutable;
use DateTimeZone;

/** Match the exported HTML controls, including optional fields and UTF-16 lengths. */
final class FieldValidator
{
    public static function accepts(array $field, string $value): bool
    {
        if ($value === '') return !$field['required'];
        $type = $field['type'];
        if ($field['choices']) return in_array($value, $field['choices'], true);
        $min = $field['min'];
        $max = $field['max'];
        if ($type === 'number') {
            return is_numeric($value) && is_finite((float)$value)
                && ($min === '' || $value >= $min) && ($max === '' || $value <= $max);
        }
        if (in_array($type, ['date','time','datetime-local'], true)) {
            $format = ['date'=>'Y-m-d','time'=>'H:i','datetime-local'=>'Y-m-d\TH:i'][$type];
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
            return $date && $date->format($format) === $value && !str_starts_with($value, '0000-');
        }
        // HTML minlength and maxlength count UTF-16 code units.
        $length = preg_match_all('/./us', $value) + preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $value);
        if (($min !== '' && $length < $min) || ($max !== '' && $length > $max)) return false;
        return match ($type) {
            'email' => (bool)filter_var($value, FILTER_VALIDATE_EMAIL),
            'url' => preg_match('~^https?://~i', $value) && filter_var($value, FILTER_VALIDATE_URL),
            'text','textarea','tel' => true,
            default => false,
        };
    }
}
