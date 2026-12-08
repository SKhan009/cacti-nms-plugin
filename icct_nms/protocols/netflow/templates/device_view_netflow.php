<?php require_once __DIR__ . '/../services/netflow_templates.php'; ?>
<!-- Device flow summaries show collector observations for the selected device and time window. -->
<section
    id="view-netflow"
    data-cacti-base="<?= icct_nms_h($config['url_path']) ?>"
    data-timezone="<?= htmlspecialchars(date_default_timezone_get(), ENT_QUOTES, 'UTF-8') ?>"
    data-device-view-panel="netflow"
    hidden>
    <div class="device-history-heading">
        <h2 data-field-help="Traffic summaries and records sent to the collector by this device. Each tab keeps its own filters.">NetFlow / IPFIX</h2>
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
    <p id="netflow-last-report" role="status">Last report date and time: —</p>
    <p
        id="netflow-feedback"
        role="alert"></p>
    <?php $netflowViews = [
        'overview' => 'Overview',
        'hosts' => 'Top Talkers',
        'protocols' => 'Protocols',
        'applications' => 'Applications',
        'conversations' => 'Conversations',
        'overuse' => 'Over-utilization',
        'records' => 'Traffic Records',
        'anomalies' => 'Attacks / DoS & Alerts',
    ]; ?>
    <div class="fcaps-tabs" role="tablist" aria-label="NetFlow views">
        <?php foreach ($netflowViews as $key => $label): ?>
            <button type="button" role="tab" id="netflow-tab-<?= $key ?>"
                aria-controls="netflow-panel-<?= $key ?>" aria-selected="<?= $key === 'overview' ? 'true' : 'false' ?>"
                tabindex="<?= $key === 'overview' ? '0' : '-1' ?>"><?= $label ?></button>
        <?php endforeach; ?>
    </div>
    <?php foreach ($netflowViews as $key => $label): ?>
        <section id="netflow-panel-<?= $key ?>" role="tabpanel" aria-labelledby="netflow-tab-<?= $key ?>"
            <?= $key === 'overview' ? '' : 'hidden' ?>>
            <?php if ($key === 'overview'): ?>
                <section id="netflow-device-readings" aria-labelledby="netflow-live-title">
                    <h3
                        id="netflow-live-title"
                        data-field-help="Latest completed Cacti RRD interval, shared with the native graphs and graph threshold alarms. Missing or stale samples show a dash. Detailed reports use stored flow records.">Latest Traffic Readings</h3>
                    <p
                        id="netflow-live-status"
                        tabindex="0" role="status">Loading the last five minutes of traffic…</p>
                    <div class="netflow-summary netflow-live-summary">
                        <?php foreach (icct_nms_netflow_metrics() as $metric => [$metricLabel, $unit]): if (!in_array($metric, ['bandwidth','packet_rate','flows','destinations'], true)) continue; ?>
                            <div>
                                <span><?= icct_nms_h($metric === 'distributed_syn_rate' ? 'Peak distributed TCP SYN rate' : $metricLabel) ?></span>
                                <strong
                                    data-netflow-live="<?= icct_nms_h($metric) ?>"
                                    data-unit="<?= icct_nms_h($unit) ?>">—</strong>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <a href="inventory/controllers/device.php?id=<?= (int) $id ?>&amp;view=1#view-graphs">View NetFlow graphs</a>
                </section>
            <?php endif; ?>
            <form class="device-history-filters netflow-filters" data-netflow-view="<?= $key ?>"
                data-device-id="<?= (int) $id ?>" aria-label="<?= $label ?> filters">
                <label class="field">
                    <span data-field-help="Choose a recent time window or enter both dates and times for a custom range.">Time range</span>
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
                <div class="device-history-actions">
                    <button
                        class="button"
                        type="reset">Reset</button>
                    <?php if (in_array($key, ['hosts', 'protocols', 'applications', 'conversations', 'overuse'], true)): ?>
                        <a class="button" data-netflow-report-export="<?= $key ?>"
                            href="protocols/netflow/controllers/netflow.php?id=<?= (int) $id ?>&amp;export=breakdown&amp;group=<?= $key ?>">Export Report CSV</a>
                    <?php endif; ?>
                    <?php if ($key === 'records'): ?>
                        <a class="button" id="netflow-export" data-tooltip="Download all traffic records matching the filters on this tab."
                            href="protocols/netflow/controllers/netflow.php?id=<?= (int) $id ?>&amp;export=1">Export CSV</a>
                    <?php endif; ?>
                </div>
            </form>
            <?php if ($key === 'overview'): ?>
                <?php $bandwidthGraph = (int) db_fetch_cell_prepared(
                    'SELECT gl.id FROM graph_local gl JOIN graph_templates gt ON gt.id=gl.graph_template_id WHERE gl.host_id=? AND gt.hash=? ORDER BY gl.id LIMIT 1',
                    [(int) $id, icct_nms_netflow_template_hash('graph:bandwidth')],
                ); ?>
                <?php if ($bandwidthGraph): ?>
                    <div class="netflow-chart-panel">
                        <h3>Bandwidth history</h3>
                        <a href="<?= icct_nms_h($config['url_path']) ?>graph.php?local_graph_id=<?= $bandwidthGraph ?>">
                            <img id="netflow-native-chart" data-graph-url="<?= icct_nms_h($config['url_path']) ?>graph_image.php?local_graph_id=<?= $bandwidthGraph ?>&amp;rra_id=0"
                                alt="Cacti NetFlow bandwidth graph" style="max-width:100%;height:auto">
                        </a>
                    </div>
                <?php endif; ?>
            <?php elseif (in_array($key, ['hosts', 'protocols', 'applications', 'conversations', 'overuse'], true)): ?>
                <h3 data-field-help="Ranks matching traffic by bytes. Bars show traffic share; Mbps is the average over the selected period. Application identity comes from the exporter when available; service-port estimates are labelled."><?= icct_nms_h($label) ?></h3>
                <?php if ($key === 'overuse'): ?><p id="netflow-overuse-explanation" role="status"></p><?php endif; ?>


                <div
                    class="netflow-rankings"
                    id="netflow-rankings-<?= $key ?>"></div>
            <?php elseif ($key === 'records'): ?>
                <h3 data-field-help="Each row shows one stored flow. The Application column indicates how the application was identified when that information is available.">Traffic Records</h3>
                <div class="device-record-list" id="netflow-records"></div>
                <footer class="inventory-pagination">
                    <label>Items per page:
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


                <a class="button" id="netflow-anomalies-export" href="protocols/netflow/controllers/netflow.php?id=<?= (int) $id ?>&amp;export=events">Export alerts CSV</a>
                <h3 data-field-help="Device-wide findings: network scans, SYN/UDP/ICMP floods, worm-like propagation, malicious-IP matches and high utilization. These are suspected patterns, not confirmed attacks or infections. Expand Why to see the measured evidence.">Attack &amp; traffic findings</h3>
                <p id="netflow-anomaly-status" role="status" tabindex="0"></p>
                <ul id="netflow-graph-alerts"></ul>
                <div class="site-table-wrap">
                    <table class="site-table">
                        <thead>
                            <tr>
                                <th>Updated (IST)</th>
                                <th>Severity</th>
                                <th>Status</th>
                                <th>What happened / Why</th>
                                <th>Alarm</th>
                            </tr>
                        </thead>
                        <tbody id="netflow-events"></tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</section>
