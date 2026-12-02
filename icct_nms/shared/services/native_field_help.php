<?php

/** Plain-text help from the installed Cacti version, without executing page controllers. */
function icct_nms_help_plain_text(string $text): string
{
    $text = preg_replace('~<(?:br\s*/?|/p|/li|/div)>~i', ' ', $text);
    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

/** Decode a PHP string literal, never eval source or invoke arbitrary functions. */
function icct_nms_help_literal(array $token): string
{
    if ($token[0] !== T_CONSTANT_ENCAPSED_STRING) return '';
    $value = substr($token[1], 1, -1);
    return $token[1][0] === "'"
        ? preg_replace_callback('/\\\\([\\\\\'])/', static fn($m) => $m[1], $value)
        : stripcslashes($value);
}

function icct_nms_help_description(array $expression): string
{
    if (count($expression) === 1 && is_array($expression[0])) {
        return icct_nms_help_literal($expression[0]);
    }
    if (count($expression) === 4 && is_array($expression[0]) &&
        $expression[0][0] === T_STRING && $expression[0][1] === '__' &&
        $expression[1] === '(' && is_array($expression[2]) && $expression[3] === ')') {
        $text = icct_nms_help_literal($expression[2]);
        return $text !== '' && function_exists('__') ? __($text) : $text;
    }
    return ''; // Computed descriptions come from loaded metadata, if available.
}

/** Read one literal form array, without evaluating any of its values. */
function icct_nms_help_array(array $tokens, int &$position): array
{
    $fields = []; $depth = 1; $field = ''; $count = count($tokens);
    for ($position++; $position < $count && $depth; $position++) {
        $t = $tokens[$position];
        if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING &&
            is_array($tokens[$position + 1] ?? null) && $tokens[$position + 1][0] === T_DOUBLE_ARROW) {
            if ($depth === 1) $field = icct_nms_help_literal($t);
            if ($depth === 2 && $field !== '' && icct_nms_help_literal($t) === 'description') {
                $expr = []; $nested = 0;
                for ($k = $position + 2; $k < $count; $k++) {
                    $part = $tokens[$k];
                    if (!$nested && in_array($part, [',', ')', ']'], true)) break;
                    if (in_array($part, ['(', '[', '{'], true)) $nested++;
                    if (in_array($part, [')', ']', '}'], true)) $nested--;
                    $expr[] = $part;
                }
                $text = icct_nms_help_plain_text(icct_nms_help_description($expr));
                if ($text !== '') $fields[$field] = $text;
            }
        }
        if (in_array($t, ['(', '[', '{'], true)) $depth++;
        if (in_array($t, [')', ']', '}'], true)) $depth--;
    }
    return $fields;
}

/** Extract allowlisted arrays and Cacti's array unions; never run page controllers. */
function icct_nms_help_from_source(string $source, array $variables): array
{
    $tokens = array_values(array_filter(token_get_all($source), static fn($t) =>
        !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $result = [];
    $count = count($tokens);
    for ($i = 0; $i < $count - 2; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_VARIABLE ||
            !in_array(substr($token[1], 1), $variables, true) || $tokens[$i + 1] !== '=') continue;
        $variable = substr($token[1], 1);
        $position = $i + 2; $fields = [];
        while ($position < $count) {
            $part = $tokens[$position];
            if (is_array($part) && $part[0] === T_VARIABLE) {
                $fields += $result[substr($part[1], 1)] ?? [];
                $position++;
            } else {
                if (is_array($part) && $part[0] === T_ARRAY) $position++;
                if (!in_array($tokens[$position] ?? null, ['(', '['], true)) break;
                $fields += icct_nms_help_array($tokens, $position);
            }
            if (($tokens[$position] ?? null) !== '+') break;
            $position++;
        }
        if (($tokens[$position] ?? null) === ';') $result[$variable] = $fields;
        $i = max($i, $position - 1);
    }
    return $result;
}

function icct_nms_native_field_help(): array
{
    global $config;
    static $help;
    if (isset($help)) return $help;
    $sources = [
        'include/global_form.php' => ['fields_snmp_item', 'fields_snmp_item_with_oids', 'fields_snmp_item_with_retry', 'fields_host_edit', 'fields_host_template_edit', 'struct_data_source', 'struct_data_source_item', 'struct_graph', 'struct_graph_item', 'fields_automation_graph_rules_edit1', 'fields_automation_graph_rules_edit2', 'fields_automation_graph_rules_edit3'],
        'automation_networks.php' => ['fields'],
        'sites.php' => ['fields_site_edit'],
        'automation_templates.php' => ['fields_automation_template_edit'],
    ];
    $definitions = [];
    foreach ($sources as $file => $variables) {
        $path = ($config['base_path'] ?? '') . '/' . $file;
        if (is_readable($path)) {
            $definitions = array_replace($definitions, icct_nms_help_from_source((string) file_get_contents($path), $variables));
        }
        foreach ($variables as $variable) {
            // Controller-local $fields is deliberately read only from its own source.
            if ($variable === 'fields' || !is_array($GLOBALS[$variable] ?? null)) continue;
            foreach ($GLOBALS[$variable] as $key => $definition) {
                if (!is_array($definition) || !is_string($definition['description'] ?? null)) continue;
                $text = icct_nms_help_plain_text($definition['description']);
                if ($text !== '') $definitions[$variable][$key] = $text;
            }
        }
    }
    return $help = [
        'device' => array_replace($definitions['fields_snmp_item_with_retry'] ?? [], $definitions['fields_host_edit'] ?? []),
        'device_template' => $definitions['fields_host_template_edit'] ?? [],
        'graph' => $definitions['struct_graph'] ?? [],
        'graph_item' => $definitions['struct_graph_item'] ?? [],
        'data_source' => $definitions['struct_data_source'] ?? [],
        'data_source_item' => $definitions['struct_data_source_item'] ?? [],
        'network' => $definitions['fields'] ?? [],
        'site' => $definitions['fields_site_edit'] ?? [],
        'device_rule' => $definitions['fields_automation_template_edit'] ?? [],
        'graph_rule' => array_replace($definitions['fields_automation_graph_rules_edit1'] ?? [],
            $definitions['fields_automation_graph_rules_edit2'] ?? [], $definitions['fields_automation_graph_rules_edit3'] ?? []),
    ];
}
