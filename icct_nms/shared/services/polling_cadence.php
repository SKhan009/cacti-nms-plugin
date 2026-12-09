<?php

/** Workers outlive Cacti's option cache; always read the current base schedule. */
function icct_nms_poller_seconds(): int
{
    $seconds = (int) read_config_option('poller_interval', true);
    if ($seconds < 1) throw new RuntimeException('Configure a positive Cacti poller interval.');
    return $seconds;
}

/** Native sources run on the first base poll at or beyond their configured step. */
function icct_nms_effective_poll_interval(int $pollerSeconds, int $sourceSeconds): int
{
    $pollerSeconds = max(1, $pollerSeconds);
    return $pollerSeconds * max(1, (int) ceil($sourceSeconds / $pollerSeconds));
}
