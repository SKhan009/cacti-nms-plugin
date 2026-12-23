<?php

/**
 * Check the installed schema marker before using plugin tables. Stop requests during
 * incomplete upgrades to prevent incompatible writes.
 */

function icct_backend_database_ready()
{
    return db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [
        'icct_nms_schema_version',
    ]) === '1.2.11';
}

function icct_backend_require_database()
{
    if (!icct_backend_database_ready()) {
        http_response_code(503);
        die(
            'ICCT NMS database upgrade is required. Back up the database and run the ICCT NMS ' .
                'upgrade from Cacti Plugin Management. No fallback schema is used.'
        );
    }
}
