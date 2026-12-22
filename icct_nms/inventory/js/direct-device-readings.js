(() => {
    'use strict';
    const panel = document.querySelector('#device-direct-readings');
    if (!panel) return;
    const get = id => panel.querySelector('#direct-' + id);
    const form = panel.querySelector('#device-direct-filters');
    const scope = get('oid-scope'), category = get('category'), search = get('search');
    const read = get('read'), clear = get('clear'), status = get('status'), body = get('rows');
    const size = get('page-size'), prev = get('prev'), next = get('next'), more = get('more'), count = get('count');
    const records = new Map();
    let cursor = '', complete = false, currentScope = '', busy = false, page = 0, started = false, issue = '';
    const node = (tag, text) => { const el = document.createElement(tag); el.textContent = text; return el; };
    const value = x => x === null || x === undefined || x === '' ? '—' : String(x);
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
            if (row.mib === 'ENTITY-SENSOR-MIB' && row.name.startsWith('entPhySensor')) {
                const meta = sensorMeta.get(row.index) || {};
                meta[row.name] = row;
                sensorMeta.set(row.index, meta);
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
            if (row.mib === 'ENTITY-SENSOR-MIB' && row.name === 'entPhySensorValue') {
                const meta = sensorMeta.get(row.index) || {};
                const numeric = name => /^-?\d+$/.test(meta[name]?.value || '') ? Number(meta[name].value) : NaN;
                const sensorType = numeric('entPhySensorType'), scale = numeric('entPhySensorScale'), precision = numeric('entPhySensorPrecision');
                const unit = {3:'V AC',4:'V DC',5:'A',6:'W',7:'Hz',8:'°C',9:'% RH',10:'RPM',11:'m³/min'}[sensorType];
                const raw = /^-?\d+$/.test(row.value) ? Number(row.value) : NaN;
                if (unit && Number.isInteger(scale) && scale>=1 && scale<=17 && Number.isInteger(precision) &&
                    precision>=-8 && precision<=9 && Number.isFinite(raw) && numeric('entPhySensorOperStatus')===1) {
                    const physical = raw * 10 ** ((scale-9)*3-Math.max(0,precision));
                    if (Number.isFinite(physical)) { interpreted=String(Number(physical.toPrecision(12))); units=unit; }
                }
            }
            return {...row, category, instance:instance || '', interpreted, units};
        });
    }
    function friendly(row) {
        const known = {sysName:'Device name',sysDescr:'System description',sysUpTime:'System uptime',sysObjectID:'Device object ID',
            ifDescr:'Interface description',ifName:'Interface name',ifAdminStatus:'Administrative status',ifOperStatus:'Operational status',
            ifInOctets:'Received octets',ifOutOctets:'Transmitted octets',ifHCInOctets:'Received octets (64-bit)',ifHCOutOctets:'Transmitted octets (64-bit)',
            hrProcessorLoad:'CPU utilization',entPhySensorValue:row.category==='Temperature' ? 'Temperature' : row.category==='Fan' ? 'Fan speed' : 'Sensor value'};
        return known[row.name] || (row.name ? row.name.replace(/([a-z0-9])([A-Z])/g,'$1 $2') : 'Unresolved OID');
    }
    function render() {
        const all = enrich(), groups = [...new Set(all.map(row=>row.category))].sort();
        const selected = category.value;
        category.replaceChildren(new Option('All categories',''), ...groups.map(group=>new Option(group,group)));
        category.value = groups.includes(selected) ? selected : '';
        const phrase = search.value.trim().toLowerCase();
        const shown = all.filter(row=>(!category.value || row.category===category.value) &&
            (!phrase || [friendly(row),row.name,row.oid,row.index,row.value,row.interpreted,row.enum_label,row.instance,row.category,row.mib].join(' ').toLowerCase().includes(phrase)));
        const limit = Number(size.value) || 50;
        page = Math.max(0,Math.min(page,Math.ceil(shown.length/limit)-1));
        const fragment = document.createDocumentFragment();
        for (const row of shown.slice(page*limit,(page+1)*limit)) {
            const tr = document.createElement('tr'), label = node('td',friendly(row));
            if (row.name && friendly(row)!==row.name) label.append(node('small',row.name));
            if (row.instance) label.append(node('small',row.instance));
            const oid = document.createElement('td'); oid.append(node('code',row.oid));
            const raw = value(row.value) + (row.enum_label ? ' ('+row.enum_label+')' : '');
            const reading=node('td',row.interpreted || raw);
            if (row.interpreted) reading.append(node('small','Raw: '+raw));
            tr.append(label,oid,node('td',value(row.index)),reading,node('td',value(row.units)),node('td',row.type),
                node('td',row.category),node('td',row.oid_type),node('td',value(row.mib)),node('td',new Date(row.read_at*1000).toLocaleString()));
            fragment.append(tr);
        }
        if (!shown.length) {
            const tr = document.createElement('tr'),td = node('td',all.length ? 'No readings match these filters.' :
                issue || (started ? 'No accessible readings returned.' : 'Select Read device to retrieve live SNMP readings.'));
            td.colSpan = 10; tr.append(td); fragment.append(tr);
        }
        body.replaceChildren(fragment);
        count.textContent = shown.length ? (page*limit+1)+'–'+Math.min((page+1)*limit,shown.length)+' of '+shown.length+' items' : '0 items';
        prev.disabled = page===0; next.disabled = (page+1)*limit>=shown.length;
        clear.disabled = !(category.value || phrase);
        more.hidden = !started || complete || !cursor;
        more.disabled = busy || scope.value!==currentScope;
        read.disabled = busy; scope.disabled = busy;
    }
    async function collect(append) {
        if (busy || (append && (!cursor || scope.value!==currentScope))) return;
        if (!append) {
            records.clear(); cursor=''; complete=false; page=0; currentScope=scope.value; issue='';
            category.value=''; search.value='';
        }
        started=true; busy=true; status.textContent='Reading device through SNMP…'; render();
        try {
            const data = new FormData(form);
            data.set('action','direct_device_readings'); data.set('scope',currentScope); data.set('cursor',cursor);
            const response = await fetch(panel.dataset.url,{method:'POST',body:data,credentials:'same-origin',cache:'no-store'});
            const result = await response.json();
            if (!response.ok) throw Error(result.error || 'Device read failed.');
            for (const row of result.rows) records.set(row.oid,row);
            cursor=result.next || ''; complete=result.complete; issue=result.error || '';
            status.textContent=records.size+' actual OID readings. '+(issue || (complete ? 'Read complete.' : 'More OIDs may be available; select Read more OIDs.'))+
                (result.warnings?.length ? ' '+result.warnings.join(' ') : '');
        } catch (error) {
            issue=error.message; status.textContent=issue+(records.size ? ' Earlier readings remain visible with their original read times.' : '');
        } finally { busy=false; render(); }
    }
    form.addEventListener('submit',event=>{event.preventDefault();collect(false);});
    more.addEventListener('click',()=>collect(true));
    scope.addEventListener('change',()=>{records.clear();cursor='';complete=false;started=false;issue='';page=0;status.textContent='Select Read device to read the selected OID scope.';render();});
    for (const el of [category,search,size]) el.addEventListener(el===search?'input':'change',()=>{page=0;render();});
    clear.addEventListener('click',()=>{category.value=search.value='';page=0;render();search.focus();});
    prev.addEventListener('click',()=>{page--;render();}); next.addEventListener('click',()=>{page++;render();});
    render();
})();
