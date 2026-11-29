<?php

/** Device-owned rules take precedence over the alarm defaults for its assigned type. */
function icct_nms_type_alarm_defaults($id, string $group): array
{
    if (!$id) return [];
    $row = db_fetch_row_prepared("SELECT c.category_id,c.device_type,m.meta_value
        FROM plugin_icct_nms_device_classification c
        JOIN plugin_icct_nms_meta m ON m.meta_key='device_type_profiles'
        WHERE c.host_id=? AND c.device_type<>''", [(int) $id]);
    if (!$row) return [];
    foreach (json_decode($row['meta_value'], true) ?: [] as $type) {
        if ((int) $row['category_id'] === (int) $type['category_id'] && $row['device_type'] === $type['name']) {
            return $type['alarms'][$group] ?? [];
        }
    }
    return [];
}
