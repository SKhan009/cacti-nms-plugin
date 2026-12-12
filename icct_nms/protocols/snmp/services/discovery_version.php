<?php

/** Use Cacti's selected version. Authentication belongs to the SNMP collector. */
function icct_nms_discovery_version_selected($version): bool
{
    return in_array($version, [1, 2, 3, '1', '2', '3'], true);
}

function icct_nms_require_discovery_version($version): void
{
    if (!icct_nms_discovery_version_selected($version)) {
        throw new InvalidArgumentException('Awaiting collection method. Configure SNMP to run discovery.');
    }
}
