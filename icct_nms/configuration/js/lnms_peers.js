(function () {
    'use strict';
    const peerFormData = document.querySelector('#lnmsPeerCollectors');
    const dashboardPath = new URL('dashboard/controllers/topology.php', document.baseURI).pathname;
    const peerStorageKey = 'icct-nms:birds-peers:' + dashboardPath;
    const nativeAddresses = JSON.parse(peerFormData.textContent);
    const peerList = document.querySelector('#birdsPeers');
    const discoverButton = document.querySelector('#birdsDiscover');
    const discoveryStatus = document.querySelector('#birdsDiscoveryStatus');
    const peerForm = document.querySelector('#birdsPairByIp');
    const peerAddress = document.querySelector('#birdsPeerAddress');
    const discoveredPeers = new Set();
    const pairedPeers = new Set();
    const isPeerAddress = (value) =>
        typeof value === 'string' && /^(?:[0-9]{1,3}\.){3}[0-9]{1,3}$/.test(value) &&
        value.split('.').every((part) => Number(part) <= 255 && String(Number(part)) === part);

    try {
        const saved = JSON.parse(localStorage.getItem(peerStorageKey) || '[]');
        if (Array.isArray(saved)) saved.filter(isPeerAddress).forEach((ip) => pairedPeers.add(ip));
    } catch {
        discoveryStatus.textContent = 'Saved peer preferences are unavailable.';
    }

    function renderPeers() {
        peerList.replaceChildren();
        const addresses = new Set([...pairedPeers, ...discoveredPeers]);
        document.querySelector('#birdsPeersEmpty').hidden = addresses.size > 0;
        for (const address of addresses) {
            const paired = pairedPeers.has(address);
            const item = document.createElement('li');
            const status = discoveredPeers.has(address) ? 'Discovered on local network' : 'Saved peer';
            item.append(address + ' · ' + status + ' ');
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'button';
            button.textContent = paired ? 'Unpair' : 'Pair';
            button.setAttribute('aria-label', button.textContent + ' Cacti server ' + address);
            button.addEventListener('click', () => {
                setPeerPairing(address, !paired);
                const replacement = [...peerList.querySelectorAll('button')].find(
                    (candidate) => candidate.getAttribute('aria-label').endsWith(' ' + address),
                );
                (replacement || discoverButton).focus();
            });
            item.append(button);
            peerList.append(item);
        }
    }

    function setPeerPairing(address, paired) {
        if (paired) pairedPeers.add(address);
        else {
            pairedPeers.delete(address);
            try { localStorage.removeItem(peerStorageKey + ':position:' + address); } catch {}
        }
        discoveryStatus.textContent = paired ? 'Paired ' + address + '.' : 'Unpaired ' + address + '.';
        try {
            localStorage.setItem(peerStorageKey, JSON.stringify([...pairedPeers]));
        } catch {
            discoveryStatus.textContent = 'Peer changes are saved for this page only.';
        }
        renderPeers();
    }

    peerForm.addEventListener('submit', (event) => {
        event.preventDefault();
        const address = peerAddress.value.trim();
        if (!isPeerAddress(address)) {
            discoveryStatus.textContent = 'Enter a valid IPv4 address.';
        } else if (address === location.hostname || nativeAddresses.includes(address)) {
            discoveryStatus.textContent = 'This address is already shown as a Cacti collector.';
        } else {
            setPeerPairing(address, true);
            peerForm.reset();
        }
    });

    discoverButton.addEventListener('click', async () => {
        discoverButton.disabled = true;
        discoveryStatus.textContent = 'Looking for Cacti servers on the local network…';
        try {
            const response = await fetch('dashboard/controllers/topology.php?discover_cacti_peers=1', {
                credentials: 'same-origin',
                cache: 'no-store',
                signal: AbortSignal.timeout(10000),
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || 'Discovery failed.');
            const addresses = result.peers.map((peer) => peer.address).filter(isPeerAddress);
            discoveredPeers.clear();
            addresses.forEach((address) => discoveredPeers.add(address));
            discoveryStatus.textContent = addresses.length
                ? `Found ${addresses.length} Cacti server${addresses.length === 1 ? '' : 's'}.`
                : 'No Cacti servers advertised on the local network.';
            renderPeers();
        } catch (error) {
            discoveryStatus.textContent = error.message || 'Discovery failed.';
        } finally {
            discoverButton.disabled = false;
        }
    });
    renderPeers();
})();
