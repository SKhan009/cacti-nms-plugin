(() => {
    'use strict';
    const panel = document.querySelector('#device-direct-readings');
    if (!panel) return;
    const get = id => panel.querySelector('#direct-' + id);
    const form = panel.querySelector('#device-direct-filters');
    const scope = get('oid-scope'), category = get('category'), priorityFilter = get('priority'), search = get('search');
    const read = get('read'), clear = get('clear'), status = get('status'), body = get('rows');
    const size = get('page-size'), prev = get('prev'), next = get('next'), more = get('more'), count = get('count');
    const pageSelect = get('page'), pageCount = get('page-count');
    const records = new Map();
    let cursor = '', complete = false, currentScope = '', busy = false, page = 0, started = false, issue = '';
    let interval = Number(panel.dataset.pollerSeconds) * 1000;
    let due = 0, timer, sweep = 0;
    const visible = () => !document.hidden && !panel.closest('[hidden]');
    // This is an interactive read, not another background device poller.
    // Use the Cacti cadence returned by the authorized endpoint, even after it changes.
    function schedule() {
        clearTimeout(timer);
        if (Number.isFinite(interval) && interval > 0 && visible()) {
            timer = setTimeout(tick, Math.max(0, due - Date.now()));
        }
    }
    function tick() {
        if (!visible() || busy) return;
        if (Date.now() < due) { schedule(); return; }
        // Continue large SNMP trees instead of repeatedly reading their first 200 objects.
        // After a completed walk, start a fresh sweep at the next poller interval.
        collect(started && !complete && !!cursor && currentScope === scope.value, true);
    }
    const node = (tag, text) => { const el = document.createElement(tag); el.textContent = text; return el; };
    const value = x => x === null || x === undefined || x === '' ? '—' : String(x);
    const priorityNames = {high:'High priority',monitor:'Monitor',info:'Information',mib:'MIB required'};
    const priorityOf = row => {
        const key = row.priority || (row.name ? 'info' : 'mib');
        return Object.prototype.hasOwnProperty.call(priorityNames, key) ? key : 'info';
    };
    priorityFilter.replaceChildren(new Option('All priorities',''),
        ...Object.entries(priorityNames).map(([key,label])=>new Option(label,key)));
    // Use the returned sensor type and index, not assumed sensor counts or model names.
    function enrich() {
        const sensors = new Map(), sensorMeta = new Map(), entities = new Map(), entityClasses = new Map(), interfaces = new Map();
        for (const row of records.values()) {
            if (row.name === 'entPhysicalClass' && row.mib === 'ENTITY-MIB') {
                const label = String(row.enum_label || row.value).toLowerCase();
                const type = {fan:'Fan',powersupply:'Power supply',battery:'Battery',cpu:'CPU',sensor:'Hardware sensors',port:'Interface'}[label];
                if (type) entityClasses.set(row.index,type);
            }
            if (row.name === 'entPhysicalName' && row.value) entities.set(row.index, row.value);
            if (['ifName','ifDescr'].includes(row.name) && row.value) interfaces.set(row.index, row.value);
            if (/^(ENTITY-SENSOR-MIB|CISCO-ENTITY-SENSOR-MIB)$/.test(row.mib) && /^ent(?:Phy)?Sensor/.test(row.name)) {
                const key = row.mib+'|'+row.index;
                const meta = sensorMeta.get(key) || {};
                meta[row.name] = row;
                sensorMeta.set(key, meta);
            }
            if (/^ent(?:Phy)?SensorType$/i.test(row.name)) {
                const label = String(row.enum_label || row.value).toLowerCase();
                const kind = /celsius|temperature/.test(label) ? 'Temperature' : /rpm|shaft|fan/.test(label) ? 'Fan' :
                    /volts|amperes|watts/.test(label) ? 'Power supply' : 'Hardware sensors';
                sensors.set(row.mib + '|' + row.index, kind);
            }
        }
        return [...records.values()].map(row => {
            const sensor = /^ent(?:Phy)?Sensor/i.test(row.name);
            const category = sensor ? sensors.get(row.mib + '|' + row.index) || row.category : row.mib==='ENTITY-MIB' ? entityClasses.get(row.index) || row.category : row.category;
            const instance = sensor || row.mib === 'ENTITY-MIB' ? entities.get(row.index) :
                row.category === 'Interface' ? interfaces.get(row.index) : '';
            // Only decode standard sensor values if the device supplied the complete same-index metadata.
            let interpreted = '', units = row.units;
            if (((row.mib === 'ENTITY-SENSOR-MIB' && row.name === 'entPhySensorValue') || (row.mib === 'CISCO-ENTITY-SENSOR-MIB' && row.name === 'entSensorValue'))) {
                const meta = sensorMeta.get(row.mib+'|'+row.index) || {};
                const cisco = row.mib === 'CISCO-ENTITY-SENSOR-MIB';
                const prefix = cisco ? 'entSensor' : 'entPhySensor';
                const numeric = suffix => /^-?\d+$/.test(meta[prefix+suffix]?.value || '') && meta[prefix+suffix].sweep===row.sweep ? Number(meta[prefix+suffix].value) : NaN;
                const sensorType = numeric('Type'), scale = numeric('Scale'), precision = numeric('Precision');
                const unit = {3:'V AC',4:'V DC',5:'A',6:'W',7:'Hz',8:'°C',9:'% RH',10:'RPM',11:'m³/min'}[sensorType];
                const raw = /^-?\d+$/.test(row.value) ? Number(row.value) : NaN;
                if (unit && Number.isInteger(scale) && scale>=1 && scale<=17 && Number.isInteger(precision) &&
                    precision>=-8 && precision<=9 && Number.isFinite(raw) && Math.abs(raw)<1000000000 &&
                    numeric(cisco?'Status':'OperStatus')===1) {
                    const exponent = cisco && scale===14 ? 18 : cisco && scale===15 ? 15 : (scale-9)*3;
                    const physical = raw * 10 ** (exponent-Math.max(0,precision));
                    if (Number.isFinite(physical)) { interpreted=String(Number(physical.toPrecision(12))); units=unit; }
                }
            }
            if (sensor && /(?:Value|OperStatus|Status)$/.test(row.name) && !/Threshold/.test(row.name)) {
                return {...row, category, instance:instance || '', interpreted, units, priority: 'high'};
            }
            return {...row, category, instance:instance || '', interpreted, units};
        });
    }
    function friendly(row) {
        const known = {sysName:'Device name',sysDescr:'System description',sysUpTime:'System uptime',sysObjectID:'Device object ID',
            ifDescr:'Interface description',ifName:'Interface name',ifAdminStatus:'Administrative status',ifOperStatus:'Operational status',
            ifInUcastPkts:'Received unicast packets',ifOutUcastPkts:'Transmitted unicast packets',
            ifInNUcastPkts:'Received non-unicast packets',ifOutNUcastPkts:'Transmitted non-unicast packets',
            ifInDiscards:'Incoming packet discards',ifOutDiscards:'Outgoing packet discards',ifInErrors:'Incoming packet errors',ifOutErrors:'Outgoing packet errors',
            ifInUnknownProtos:'Unknown protocol packets',ifOutQLen:'Output queue length',ifSpecific:'Interface-specific OID',
            atIfIndex:'Address mapping interface index',atPhysAddress:'Mapped physical address',atNetAddress:'Mapped network address',
            ipForwarding:'IP forwarding',ipDefaultTTL:'Default IP hop limit',
            ifInOctets:'Received octets',ifOutOctets:'Transmitted octets',ifHCInOctets:'Received octets (64-bit)',ifHCOutOctets:'Transmitted octets (64-bit)',
            hrProcessorLoad:'CPU utilization',entPhySensorValue:row.category==='Temperature' ? 'Temperature' : row.category==='Fan' ? 'Fan speed' : 'Sensor value', entSensorValue:row.category==='Temperature' ? 'Temperature' : row.category==='Fan' ? 'Fan speed' : 'Sensor value'};
        return known[row.name] || (row.name ? row.name.replace(/([a-z0-9])([A-Z])/g,'$1 $2') : 'Unknown parameter (MIB required)');
    }
    function render() {
        const all = enrich(), groups = [...new Set(all.map(row=>row.category))].sort();
        const selected = category.value;
        category.replaceChildren(new Option('All categories',''), ...groups.map(group=>new Option(group,group)));
        category.value = groups.includes(selected) ? selected : '';
        const phrase = search.value.trim().toLowerCase();
        const shown = all.filter(row=>(!priorityFilter.value || priorityOf(row)===priorityFilter.value) &&
            (!category.value || row.category===category.value) &&
            (!phrase || [friendly(row),row.name,row.oid,row.index,row.value,row.interpreted,row.enum_label,row.instance,row.category,row.mib].join(' ').toLowerCase().includes(phrase)));
        const limit = Number(size.value) || 50;
        const pages = Math.max(1, Math.ceil(shown.length/limit));
        page = Math.max(0,Math.min(page,pages-1));
        pageSelect.replaceChildren(...Array.from({length:pages}, (_, i)=>new Option(String(i+1),String(i+1))));
        pageSelect.value = String(page+1);
        pageSelect.disabled = pages===1;
        pageCount.textContent = 'of '+pages+(pages===1?' page':' pages');
        const fragment = document.createDocumentFragment();
        for (const row of shown.slice(page*limit,(page+1)*limit)) {
            const tr = document.createElement('tr'), label = document.createElement('td');
            label.append(node('div', friendly(row)));
            const priority = priorityOf(row);
            const tag = node('span',priorityNames[priority]);
            tag.className = 'direct-monitor-priority';
            tag.dataset.priority = priority;
            const tagLine = document.createElement('div');
            tagLine.className = 'direct-monitor-priority-line';
            tagLine.append(tag);
            label.append(tagLine);
            if (row.name && friendly(row)!==row.name) label.append(node('small',row.name));
            if (row.instance) label.append(node('small',row.instance));
            const oid = document.createElement('td'); oid.append(node('code',row.oid));
            const raw = (row.value === '' ? '(Empty string)' : value(row.value)) + (row.enum_label ? ' ('+row.enum_label+')' : '');
            const reading=node('td',row.interpreted || raw);
            if (row.interpreted) reading.append(node('small','Raw: '+raw));
            tr.append(label,oid,node('td',row.index || 'Unknown'),reading,node('td',row.units || 'Not declared'),node('td',row.type),
                node('td',row.category),node('td',row.oid_type),node('td',row.mib || 'MIB not available'),node('td',new Date(row.read_at*1000).toLocaleString()));
            fragment.append(tr);
        }
        if (!shown.length) {
            const tr = document.createElement('tr'),td = node('td',all.length ? 'No readings match these filters.' :
                issue || (busy ? 'Reading device…' : started ? 'No accessible readings returned.' : 'Waiting for device readings…'));
            td.colSpan = 10; tr.append(td); fragment.append(tr);
        }
        body.replaceChildren(fragment);
        count.textContent = shown.length ? (page*limit+1)+'–'+Math.min((page+1)*limit,shown.length)+' of '+shown.length+' items' : '0 items';
        prev.disabled = page===0; next.disabled = (page+1)*limit>=shown.length;
        clear.disabled = !(category.value || priorityFilter.value || phrase);
        more.hidden = !started || complete || !cursor;
        more.disabled = busy || scope.value!==currentScope;
        read.disabled = busy; scope.disabled = busy;
    }
    async function collect(append, automatic = false) {
        if (busy || (append && (!cursor || scope.value!==currentScope))) return;
        const readStarted = Date.now();
        const selectedCategory = category.value;
        if (!append) {
            sweep++; cursor=''; complete=false; currentScope=scope.value; issue='';
            if (!automatic) { records.clear(); page=0; category.value=''; search.value=''; }
        }
        started=true; busy=true; status.hidden=true; status.textContent=''; render();
        try {
            const data = new FormData(form);
            data.set('action','direct_device_readings'); data.set('scope',currentScope); data.set('cursor',cursor);
            const response = await fetch(panel.dataset.url,{method:'POST',body:data,credentials:'same-origin',cache:'no-store'});
            let result;
            try { result = await response.json(); }
            catch (_) { throw Error('Device read did not return JSON. Reload the page and check Cacti/PHP logs.'); }
            if (Number.isFinite(Number(result.poller_seconds)) && Number(result.poller_seconds)>0) interval=Number(result.poller_seconds)*1000;
            if (!response.ok || !Array.isArray(result.rows)) throw Error(result.error || 'Device read failed.');
            for (const row of result.rows) records.set(row.oid,{...row,sweep});
            if (result.complete && !result.error) for (const [oid,row] of records) if (row.sweep!==sweep) records.delete(oid);
            cursor=result.next || ''; complete=result.complete; issue=result.error || '';
            status.textContent = [issue, ...(result.warnings || [])].filter(Boolean).join(' ');
        } catch (error) {
            issue=error.message; status.textContent=issue+(records.size ? ' Earlier readings remain visible with their original read times.' : '');
        } finally { status.hidden = !status.textContent; busy=false; due=Math.max(Date.now(),readStarted+interval); if (automatic && !append && selectedCategory) { render(); category.value=selectedCategory; } render(); schedule(); }
    }
    form.addEventListener('submit',event=>{event.preventDefault();collect(false);});
    more.addEventListener('click',()=>collect(true));
    scope.addEventListener('change',()=>{records.clear();cursor='';complete=false;started=false;issue='';page=0;category.value='';render();due=0;tick();});
    for (const el of [category,priorityFilter,search,size]) el.addEventListener(el===search?'input':'change',()=>{page=0;render();});
    clear.addEventListener('click',()=>{category.value=priorityFilter.value=search.value='';page=0;render();search.focus();});
    pageSelect.addEventListener('change',()=>{page=Number(pageSelect.value)-1;render();});
    prev.addEventListener('click',()=>{page--;render();}); next.addEventListener('click',()=>{page++;render();});
    render();
    // The outer device tab can be hidden before the Cacti tab controller finishes initializing.
    document.addEventListener('visibilitychange', () => { if (visible()) tick(); else clearTimeout(timer); });
    window.addEventListener('hashchange', () => { if (visible()) tick(); });
    const outer = document.querySelector('#view-fcaps');
    if (outer) new MutationObserver(() => { if (visible()) tick(); else clearTimeout(timer); })
        .observe(outer, {attributes:true, attributeFilter:['hidden']});
    tick();
})();
