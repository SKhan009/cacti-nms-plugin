<?php
foreach (['metadata', 'repository', 'mutations', 'view'] as $service) {
    require_once dirname(__DIR__, 2) . '/user_groups/services/' . $service . '.php';
}
function icct_users_objects(): array
{
    return icct_groups_objects();
}
function icct_users_realms(): array
{
    return icct_groups_realms();
}
function icct_users_settings_fields(): array
{
    return icct_groups_settings_fields();
}
function icct_users_row_choices(): array
{
    return icct_groups_row_choices();
}
function icct_users_prepare_fields(array $sections, array $values): array
{
    return icct_groups_prepare_fields($sections, $values);
}
function icct_users_cell(array $row, string $key): string
{
    return icct_groups_cell($row, $key);
}
function icct_users_table(array $rows, array $input, array $columns): array
{
    return icct_groups_table($rows, $input, $columns);
}
function icct_users_selection($value): array
{
    return icct_groups_selection($value);
}
function icct_users_execute(string $sql, array $parameters = []): void
{
    icct_groups_execute($sql, $parameters);
}
function icct_users_validate_fields(array $fields, array $input): array
{
    return icct_groups_validate_fields($fields, $input);
}
function icct_users_name_limit(): int
{
    return 255;
}

function icct_users_protected(int $id, string $action): bool
{
    if (
        in_array($action, ['delete', 'disable', 'batch_copy'], true) &&
        ($id === (int) ($_SESSION['sess_user_id'] ?? 0) ||
            $id === (int) read_config_option('admin_user'))
    ) {
        return true;
    }
    return in_array($action, ['delete', 'enable', 'batch_copy'], true) &&
        (is_template_account($id) || $id === (int) get_guest_account());
}
