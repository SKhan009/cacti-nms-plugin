<link rel="stylesheet" href="configuration/css/lnms_peers.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/lnms_peers.css'), 0, 12) ?>">
<section class="lnms-peers" aria-labelledby="lnms-title">
<h2 id="lnms-title">Map Topology</h2>
<p>Saved peers appear in Map View and Topology. Nearby searches use location data from Cacti.</p>
<form id="birdsPairByIp">
    <div class="field">
        <label for="birdsPeerAddress">Cacti server IPv4 address</label>
        <input id="birdsPeerAddress" type="text" inputmode="decimal"
            placeholder="192.0.2.10" maxlength="15" required>
    </div>
    <button class="button primary" type="submit">Pair</button>
    <button class="button" type="button" id="birdsDiscover">Discover Cacti Servers</button>
</form>
<p id="birdsDiscoveryStatus" role="status"></p>
<h2>Peer servers</h2>
<p id="birdsPeersEmpty">No paired or discovered servers in this browser.</p>
<ul id="birdsPeers" aria-label="Cacti peers"></ul>
<?php require __DIR__ . '/gnss.php'; ?>
</section>
<script type="application/json" id="lnmsPeerCollectors"><?= json_encode(
    $peerCollectorAddresses,
    JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
) ?></script>
<script defer src="configuration/js/lnms_peers.js?v=<?= substr(
    hash_file('sha256', __DIR__ . '/../js/lnms_peers.js'),
    0,
    12,
) ?>"></script>
