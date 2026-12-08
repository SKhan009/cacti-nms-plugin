<link rel="stylesheet" href="protocols/netflow/css/device_readings.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/device_readings.css'), 0, 12) ?>">
<!-- Device flow summaries show collector observations for the selected device and time window. -->
<section
    id="view-netflow"
    data-cacti-base="<?= icct_nms_h($config['url_path']) ?>"
    data-timezone="<?= htmlspecialchars(date_default_timezone_get(), ENT_QUOTES, 'UTF-8') ?>"
    data-device-view-panel="netflow"
    hidden>
    <div class="device-history-heading">
        <h2 data-field-help="Traffic summaries and records sent to the collector by this device. Each report keeps its own filters.">NetFlow / IPFIX</h2>
        <div>
            <span
                id="netflow-health"
                role="status">Loading readings…</span>
            <button
                class="icon-button"
                type="button"
                id="netflow-refresh"
                aria-label="Refresh flow readings">↻</button>
        </div>
    </div>
    <p id="netflow-configuration" hidden></p>
    <p id="netflow-coverage" role="status" tabindex="0"></p>
    <p
        id="netflow-feedback"
        role="alert"></p>
    <?php
    $netflowTabs = [
        'overview' => ['Overview', 'Reading type', ['overview' => 'Traffic readings', 'overuse' => 'Port utilization']],
        'breakdown' => ['Traffic Breakdown', 'Report', [
            'hosts' => 'Top Talkers',
            'protocols' => 'Protocols',
            'applications' => 'Applications',
            'conversations' => 'Conversations',
        ]],
        'records' => ['Traffic Records', null, ['records' => 'Traffic Records']],
        'anomalies' => ['Anomalies & Attack', null, ['anomalies' => 'Anomalies & Attack']],
    ];
    $netflowSeverities = array_keys(icct_nms_severity_colors());
    ?>
    <div class="fcaps-tabs" role="tablist" aria-label="NetFlow views">
        <?php foreach ($netflowTabs as $tab => [$title]): ?>
            <button type="button" role="tab" id="netflow-tab-<?= $tab ?>"
                aria-controls="netflow-tabpanel-<?= $tab ?>" aria-selected="<?= $tab === 'overview' ? 'true' : 'false' ?>"
                tabindex="<?= $tab === 'overview' ? '0' : '-1' ?>"><?= icct_nms_h($title) ?></button>
        <?php endforeach; ?>
    </div>
    <?php foreach ($netflowTabs as $tab => [$title, $pickerLabel, $reports]): ?>
        <section id="netflow-tabpanel-<?= $tab ?>" role="tabpanel" aria-labelledby="netflow-tab-<?= $tab ?>"
            <?= $tab === 'overview' ? '' : 'hidden' ?>>
            <?php if ($pickerLabel !== null): ?>
                <label class="field netflow-report-picker">
                    <span><?= $pickerLabel ?></span>
                    <span class="select-wrap">
                        <select data-netflow-report>
                            <?php foreach ($reports as $key => $label): ?>
                                <option value="<?= $key ?>"><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </span>
                </label>
            <?php endif; ?>
            <?php foreach ($reports as $key => $label): ?>
                <div id="netflow-panel-<?= $key ?>" data-netflow-report-panel="<?= $key ?>"
                    <?= $key === array_key_first($reports) ? '' : 'hidden' ?>>
                    <form class="device-history-filters netflow-filters" data-netflow-view="<?= $key ?>"
                        data-device-id="<?= (int) $id ?>" aria-label="<?= icct_nms_h($label) ?> filters">
                        <label class="field">
                            <span data-field-help="Choose the report time window. Each report keeps its own selection.">Time range</span>
                            <span class="select-wrap">
                                <select name="hours">
                                    <option value="1">Last hour</option>
                                    <option
                                        value="24"
                                        selected>Last 24 hours</option>
                                    <option value="168">Last 7 days</option>
                                    <option value="720">Last 30 days</option>
                                </select>
                            </span>
                        </label>
                        <?php if (in_array($key, ['overview', 'overuse'], true)): ?>
                            <label class="field">
                                <span data-field-help="Show intervals with at least one reading marked with the selected severity.">Severity</span>
                                <span class="select-wrap">
                                    <select name="archive_severity">
                                        <option value="">All readings</option>
                                        <option value="any_alarm">Any alarm severity</option>
                                        <?php foreach ($netflowSeverities as $severity): ?>
                                            <option><?= icct_nms_h($severity) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </span>
                            </label>
                        <?php endif; ?>
                        <?php if (in_array($key, ['hosts', 'conversations', 'records'], true)): ?>
                            <?php foreach (['src_addr' => 'Source IP', 'dst_addr' => 'Destination IP'] as $name => $fieldLabel): ?>
                                <label class="field">
                                    <span data-field-help="Match the exact IPv4 or IPv6 address recorded for this endpoint. Leave blank to include all addresses."><?= $fieldLabel ?></span>
                                    <input type="text" name="<?= $name ?>" maxlength="45" autocomplete="off" spellcheck="false">
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <?php if (in_array($key, ['protocols', 'conversations', 'records'], true)): ?>
                            <label class="field">
                                <span data-field-help="Match the IP protocol number recorded by the exporter, such as TCP (6), UDP (17), ICMP (1), or ICMPv6 (58). Leave blank for all protocols.">IP protocol</span>
                                <input type="number" name="protocol" min="0" max="255" step="1" placeholder="All protocols">
                            </label>
                        <?php endif; ?>
                        <?php if (in_array($key, ['applications', 'records'], true)): ?>
                            <label class="field">
                                <span data-field-help="Match part of the application name in stored flow records, including names inferred from service ports.">Application name</span>
                                <input type="text" name="application" maxlength="120" autocomplete="off">
                            </label>
                        <?php endif; ?>
                        <?php if ($key === 'records'): ?>
                            <label class="field">
                                <span data-field-help="Find records with an interface the exporter omitted or an index absent from the latest verified device inventory.">Interface coverage</span>
                                <span class="select-wrap">
                                    <select name="interface_coverage">
                                        <option value="">All records</option>
                                        <option value="missing">Interface not reported</option>
                                        <option value="unmatched">Index not in inventory</option>
                                    </select>
                                </span>
                            </label>
                        <?php endif; ?>
                        <?php if (in_array($key, ['hosts', 'protocols', 'applications', 'conversations', 'anomalies'], true)): ?>
                            <label class="field">
                                <span data-field-help="Choose how many matching entries are shown on each page.">Rows per page</span>
                                <span class="select-wrap">
                                    <select name="<?= $key === 'anomalies' ? 'size' : 'top_n' ?>">
                                        <?php foreach ([10, 25, 50, 100] as $pageSize): ?>
                                            <option><?= $pageSize ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </span>
                            </label>
                        <?php endif; ?>
                        <?php if ($key === 'anomalies'): ?>
                            <?php
                            $findingFilters = [
                                'event_severity' => ['Severity', 'Filter findings by their recorded alarm severity.', array_combine($netflowSeverities, $netflowSeverities)],
                                'event_state' => ['Status', 'Show findings that are active or resolved.', ['Active' => 'Active', 'Resolved' => 'Resolved']],
                                'event_type' => ['Finding type', 'Match the traffic pattern reported by the detector.', [
                                    'dos' => 'DoS / DDoS', 'scan' => 'Network scan', 'malware' => 'Malware indicators / worm activity',
                                    'overuse' => 'High bandwidth / port utilization', 'custom' => 'Custom traffic rule',
                                ]],
                            ];
                            foreach ($findingFilters as $name => [$fieldLabel, $help, $choices]): ?>
                                <label class="field">
                                    <span data-field-help="<?= icct_nms_h($help) ?>"><?= $fieldLabel ?></span>
                                    <span class="select-wrap">
                                        <select name="<?= $name ?>">
                                            <option value="">All</option>
                                            <?php foreach ($choices as $value => $choice): ?>
                                                <option value="<?= icct_nms_h($value) ?>"><?= icct_nms_h($choice) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <div class="device-history-actions">
                            <?php if (in_array($key, ['hosts', 'protocols', 'applications', 'conversations', 'records'], true)): ?>
                                <button class="button primary" type="submit">Apply filters</button>
                            <?php endif; ?>
                            <button
                                class="button"
                                type="reset">Reset</button>
                            <?php if (in_array($key, ['hosts', 'protocols', 'applications', 'conversations', 'overuse'], true)): ?>
                                <a class="button" data-netflow-report-export="<?= $key ?>"
                                    href="protocols/netflow/controllers/netflow.php?id=<?= (int) $id ?>&amp;export=breakdown&amp;group=<?= $key ?><?= $key === 'overuse' ? '' : '&amp;all_matches=1' ?>"><?= $key === 'overuse' ? 'Export Readings CSV' : 'Export Report CSV' ?></a>
                            <?php endif; ?>
                            <?php if ($key === 'anomalies'): ?>
                                <a class="button" id="netflow-anomalies-export" data-tooltip="Download all findings matching the history filters."
                                    href="protocols/netflow/controllers/netflow.php?id=<?= (int) $id ?>&amp;export=events">Export findings CSV</a>
                            <?php endif; ?>
                            <?php if ($key === 'records'): ?>
                                <a class="button" id="netflow-export" data-tooltip="Download all traffic records matching the filters on this tab."
                                    href="protocols/netflow/controllers/netflow.php?id=<?= (int) $id ?>&amp;export=1">Export CSV</a>
                            <?php endif; ?>
                        </div>
                    </form>
                    <?php if (in_array($key, ['overview', 'overuse'], true)): ?>
                        <h3 data-field-help="<?= $key === 'overview'
                            ? 'Shows archived Cacti readings for each interval. Severity uses the graph alarm rules currently enabled for this device.'
                            : 'Shows the archived peak utilization across monitored ports. Severity uses the graph alarm rules currently enabled for this device.' ?>"><?= $key === 'overview' ? 'NetFlow readings' : 'Monitored port utilization' ?></h3>
                        <p data-netflow-archive-status role="status">Loading archived readings…</p>
                        <div class="netflow-archive-table-wrap" tabindex="0" role="region" aria-label="<?= $label ?> archived readings">
                            <table class="site-table netflow-archive-table" aria-label="<?= $label ?> archived readings"></table>
                        </div>
                        <div class="type-pagination" data-netflow-archive-pager hidden>
                            <span data-archive-range></span>
                            <span class="type-page-count" data-archive-pages></span>
                            <button class="pagination-control" type="button" data-archive-direction="-1" aria-label="Previous readings page">‹</button>
                            <button class="pagination-control" type="button" data-archive-direction="1" aria-label="Next readings page">›</button>
                        </div>
                    <?php elseif (in_array($key, ['hosts', 'protocols', 'applications', 'conversations'], true)): ?>
                        <h3 data-field-help="Ranks matching flow records by total bytes. Colored counts show exporter interface gaps, unmatched indexes, or configured indicator matches."><?= icct_nms_h($label) ?></h3>
                        <div
                            class="netflow-rankings"
                            id="netflow-rankings-<?= $key ?>"></div>
                    <?php elseif ($key === 'records'): ?>
                        <h3 data-field-help="Each row shows one stored flow. Color marks interface coverage issues or an endpoint that matches a configured indicator.">Traffic Records</h3>
                        <div class="device-record-list" id="netflow-records"></div>
                        <footer class="inventory-pagination">
                            <label><span data-field-help="Choose how many individual flow records to display on each page.">Items per page</span>
                                <span class="select-wrap">
                                    <select id="netflow-size">
                                        <option selected>10</option>
                                        <option>25</option>
                                        <option>50</option>
                                        <option>100</option>
                                    </select>
                                </span>
                            </label>
                            <span id="netflow-range"></span>
                            <div class="page-controls">
                                <input type="number" id="netflow-page" class="history-page-number"
                                    min="1" max="1" value="1" aria-label="NetFlow page">
                                <span id="netflow-pages"></span>
                                <button
                                    class="pagination-control"
                                    type="button"
                                    id="netflow-prev"
                                    aria-label="Previous NetFlow page">
                                    <svg
                                        class="pagination-arrow"
                                        viewBox="0 0 24 24"
                                        aria-hidden="true">
                                        <path d="M15 5 7 12 15 19Z" />
                                    </svg>
                                </button>
                                <button
                                    class="pagination-control"
                                    type="button"
                                    id="netflow-next"
                                    aria-label="Next NetFlow page">
                                    <svg
                                        class="pagination-arrow"
                                        viewBox="0 0 24 24"
                                        aria-hidden="true">
                                        <path d="M9 5 17 12 9 19Z" />
                                    </svg>
                                </button>
                            </div>
                        </footer>
                    <?php else: ?>

                        <h3 data-field-help="Device-wide findings: network scans, SYN/UDP/ICMP floods, worm-like propagation, malicious-IP matches and high utilization. These are suspected patterns, not confirmed attacks or infections. The findings table includes the recorded evidence and observed IPs.">Attack &amp; traffic findings</h3>
                        <p id="netflow-anomaly-status" role="status" tabindex="0"></p>
                        <p id="netflow-graph-alert-status" role="status" hidden></p>
                        <ul id="netflow-graph-alerts"></ul>
                        <h4 data-field-help="Shows stored findings by last update. The filters and export apply to this history. Current graph alerts above use the latest available readings.">Findings history</h4>
                        <div class="site-table-wrap">
                            <table class="site-table netflow-findings-table">
                                <thead>
                                    <tr>
                                        <th scope="col"><span data-field-help="Date and time when the finding first triggered. Hover to see the last update.">Triggered at</span></th>
                                        <th scope="col"><span data-field-help="The severity recorded by the detector.">Severity</span></th>
                                        <th scope="col"><span data-field-help="Active findings are still open. Resolved findings have closed.">Status</span></th>
                                        <th scope="col"><span data-field-help="Source, destination, or contributing IPs recorded by the detector.">Affected IPs</span></th>
                                        <th scope="col"><span data-field-help="Traffic measurements or an indicator match recorded by the detector.">Why it triggered</span></th>
                                        <th scope="col"><span data-field-help="Opens the linked Cacti NMS alarm when one is available.">Alarm</span></th>
                                    </tr>
                                </thead>
                                <tbody id="netflow-events"></tbody>
                            </table>
                        </div>
                        <div id="netflow-findings-pagination"></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
</section>
