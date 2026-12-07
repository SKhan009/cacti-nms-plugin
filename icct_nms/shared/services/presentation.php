<?php

/** Shared presentation data is bundled locally, independent of Internet access. */
function icct_nms_severity_colors()
{
    static $colors;
    if ($colors === null) {
        $colors = json_decode(
            file_get_contents(__DIR__ . '/../assets/severity.json'),
            true,
            32,
            JSON_THROW_ON_ERROR,
        );
    }
    return $colors;
}

/** Escape the saved label and retain its full name for colour-independent reading. */
function icct_nms_severity_badge($severity)
{
    $label = htmlspecialchars((string) $severity, ENT_QUOTES, 'UTF-8');
    return '<span class="severity-badge device-status" data-severity="' .
        $label .
        '" data-log-status="' .
        $label .
        '">' .
        $label .
        '</span>';
}

/** Format a protocol timestamp in both operator time zones without changing stored times. */
function icct_nms_protocol_time($value): string
{
    if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
        return '—';
    }
    try {
        $kolkata = new DateTimeZone('Asia/Kolkata');
        $date = is_int($value) || (is_string($value) && ctype_digit($value))
            ? new DateTimeImmutable('@' . $value)
            : new DateTimeImmutable((string) $value, $kolkata);

        return $date->setTimezone(new DateTimeZone('UTC'))->format('d-m-Y h:i:s A') . ' UTC / ' .
            $date->setTimezone($kolkata)->format('d-m-Y h:i:s A') . ' Asia/Kolkata';
    } catch (Throwable $error) {
        return '—';
    }
}
