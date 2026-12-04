<span class="field-label">Select Diagnostics Methods <span
        class="field-info"
        tabindex="0"
        role="img"
        aria-label="Information about diagnostic methods"
        data-tooltip="Choose the diagnostics available for this device. Configure packet count, hop limit and test duration alongside the selected methods.">
        <svg
            viewBox="0 0 20 20"
            aria-hidden="true">
            <circle
                cx="10"
                cy="10"
                r="8" />
            <path d="M10 9v5M10 6v.5" />
        </svg>
    </span>
</span>
<div class="diagnostics-list diagnostics-settings">
    <?php
    $selected = icct_backend_diag_tools($diag['tools'] ?? '');
    $groups = [
        ['Ping', ['ping' => 'Ping'], 'ping_count', 'Ping count', 1, 10],
        [
            'Traceroute (Hops)',
            [
                'traceroute' => 'UDP',
                'traceroute_icmp' => 'ICMP',
                'traceroute_tcp' => 'TCP',
            ],
            'trace_hops',
            'Traceroute (Hops)',
            1,
            30,
        ],
        [
            'ARP',
            [
                'arp' => 'ARP',
            ],
            '',
            '',
            0,
            0,
        ],
        [
            'iPerf3',
            ['iperf3' => 'TCP', 'iperf3_udp' => 'UDP'],
            'bandwidth_seconds',
            'Bandwidth Test (Sec)',
            1,
            30,
        ],
        ['Pathchar', ['pathchar' => 'Pathchar'], 'pathchar_hops', 'Pathchar Hops (pchar)', 1, 30],
        [
            'Netperf (Sec)',
            ['netperf' => 'Netperf (Sec)'],
            'bandwidth_seconds',
            'Bandwidth Test (Sec)',
            1,
            30,
        ],
    ];
    foreach ($generalDiscoveryLabels ?? [] as $key => $label) {
        $groups[] = [$label, [$key => $label], '', '', 0, 0];
    }
    foreach ($groups as [$group, $methods, $parameter, $caption, $min, $max]):
        $isGroup = count($methods) > 1;
        $key = array_key_first($methods);
        ?>
        <div class="diagnostic-row">
            <label class="check-row diagnostic-primary">
                <?php if ($isGroup): ?>
                    <input
                        type="checkbox"
                        <?= $group === 'iPerf3' ? 'data-iperf-group' : 'data-traceroute-group' ?>
                        aria-label="<?= icct_nms_h($group) ?>" />
                <?php else: ?>
                    <input
                        type="checkbox"
                        name="diagnostic_tools[]"
                        value="<?= $key ?>"
                        <?= in_array($key, $selected, true) ? 'checked' : '' ?> />
                <?php endif; ?> <?= icct_nms_h($group) ?>

            </label>
            <?php if ($parameter): ?>
                <div
                    class="diagnostic-parameter"
                    data-diagnostic-parameter="<?= $parameter ?>">
                    <?php icct_nms_input(
                        $caption,
                        $parameter,
                        $diag[$parameter] ??
                            [
                                'ping_count' => 4,
                                'trace_hops' => 20,
                                'bandwidth_seconds' => 10,
                                'pathchar_hops' => 20,
                            ][$parameter],
                        'number',
                        'min="' . $min . '" max="' . $max . '"',
                    ); ?>
                </div>
            <?php endif; ?>
            <?php if ($group === 'ARP'): ?>
                <input type="hidden" name="arp_types_present" value="1">
            <?php endif; ?>
            <?php if ($group === 'Pathchar'): ?>
                <div
                    class="diagnostic-extra"
                    data-diagnostic-parameter="pathchar_timeout">
                    <?php icct_nms_input(
                        'Time Limit (Sec)',
                        'pathchar_timeout',
                        $diag['pathchar_timeout'] ?? 60,
                        'number',
                        'min="10" max="120"',
                    ); ?>
                </div>
            <?php endif; ?>
            <?php if ($isGroup): ?>
                <div class="diagnostic-methods">
                    <?php foreach ($methods as $key => $label): ?>
                        <label class="check-row diagnostic-child">
                            <input
                                type="checkbox"
                                name="diagnostic_tools[]"
                                value="<?= $key ?>"
                                <?= in_array($key, $selected, true) ? 'checked' : '' ?> /> <?= icct_nms_h($label) ?>

                        </label>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
