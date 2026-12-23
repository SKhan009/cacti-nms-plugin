<?php
/** Display only. Keep raw IF-MIB values and alarm identities unchanged. */
function icct_nms_interface_label(array $port): string
{
    foreach (['description', 'name', 'alias'] as $key) {
        $text = trim((string) ($port[$key] ?? ''), " \t\r\n\"");
        if ($text === '' || preg_match('/^(?:[a-z]$|no such |end of mib|endofmibview|ifIndex [0-9]+$)/iD', $text)) continue;
        return $text;
    }
    $index = (int) ($port['index'] ?? 0);
    return $index > 0 ? 'ifIndex ' . $index : 'Not reported';
}
