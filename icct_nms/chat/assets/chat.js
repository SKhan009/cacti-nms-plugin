'use strict';
(() => {
    const $ = id => document.getElementById(id);
    let token = document.querySelector('meta[name="chat-token"]').content;
    let state, selected = null, history = new Map(), hasOlder = false, busy = false, refreshing = false, pending;
    let rendered = '', settingsSignature = '', conversationSignature = '', filter = 'all', preferenceKey = '';
    let enterToSend = true, initialSelection = true, attachmentFile=null, reading=false, readTimer;
    let requestsVisible=false, selectedRequest='', requestDirection='in', requestSignature='';
    const attachmentDrafts=new Map();
    const drafts = new Map();
    let alarmRows=[], alarmDevices=[], alarmSelection=new Set(), alarmLoad=0, alarmDestination='';
    function notice(message) { $('notice').textContent=message || ''; $('notice').hidden=!message; }
    const encoder = new TextEncoder();
    function element(tag, text, className) {
        const el = document.createElement(tag); if (text !== undefined) el.textContent = text;
        if (className) el.className = className; return el;
    }
    function error(message) { $('error').textContent = message || ''; $('error').hidden = !message; }
    function key(value) { return value ? value.node + ':' + value.user : ''; }
    function serverName(id) { return id === state.node.node_id ? state.node.name : state.peers.find(p => p.node_id === id)?.name || id; }
    function contacts(node) {
        return node === state.node.node_id ? state.users.map(u => ({id:u.id, name:u.username})) :
            state.remote_users.filter(u => u.node_id === node).map(u => ({id:u.user_id,name:u.username}));
    }
    function canSend() {
        return selected && contacts(selected.node).some(u => +u.id === +selected.user) &&
            (selected.node === state.node.node_id || state.peers.some(p => p.node_id === selected.node && +p.enabled === 1));
    }
    async function request(values, query = {}) {
        const url = new URL(location.href); url.search = ''; url.searchParams.set('api','1');
        for (const [name,value] of Object.entries(query)) url.searchParams.set(name,value);
        const options = {credentials:'same-origin', headers:{Accept:'application/json'}, cache:'no-store'};
        if (values) { options.method='POST';options.body=new FormData();for(const [name,value] of Object.entries({...values,__csrf_magic:token}))options.body.append(name,value); }
        const response = await fetch(url, options);
        let data; try { data = await response.json(); } catch (_) { throw Error('Your Cacti session may have expired. Reload Chat and sign in again.'); }
        if (!response.ok || data.error || data.status === '500') throw Error(data.error || data.responseText || 'Chat request failed.');
        if (data.token) token = data.token;
        return data;
    }
    function initials(name) { return String(name || '?').trim().split(/[\s._-]+/).map(n=>Array.from(n)[0]||'').slice(0,2).join('').toUpperCase(); }
    function avatar(name, seed) {
        let hash=0;for(const c of String(seed))hash=(hash*31+c.codePointAt(0))>>>0;
        const el=element('span',initials(name),'chat-avatar avatar-'+(hash%4));el.setAttribute('aria-hidden','true');return el;
    }
    function shortTime(timestamp) {
        const date=new Date(timestamp*1000), today=new Date(state.server_time*1000);
        return date.toDateString()===today.toDateString()?date.toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'}):date.toLocaleDateString([],{month:'short',day:'numeric'});
    }
    function otherParticipant(c) {
        return c.source_node===state.node.node_id && +c.source_user===+state.me.id ?
            {node:c.target_node,user:c.target_user,name:c.target_name} : {node:c.source_node,user:c.source_user,name:c.source_name};
    }
    // Dashboard names may differ in case or use the local DNS suffix.
    // Only a unique enabled peer may be preselected; never fall back to this server.
    function dashboardTarget(params) {
        if (params.get('target_local') === '1') return state.node.node_id;
        const normalize = value => String(value || '').trim().toLowerCase().replace(/\.local\.?$/, '');
        const names = [params.get('target_server'), params.get('target_name')].map(normalize).filter(Boolean);
        const matches = state.peers.filter(p => +p.enabled === 1 && names.includes(normalize(p.name)));
        return matches.length === 1 ? matches[0].node_id : null;
    }
    function openDashboardTarget() {
        const params = new URL(location.href).searchParams;
        if (!params.has('target_server')) return false;
        const node = dashboardTarget(params);
        activateTab($('tab-chatting'));
        if (node) {
            $('server').value = node;
            $('recipient').value = '';
            selectionOptions();
            $('new-chat-dialog').showModal();
            $('recipient').focus();
        } else {
            error('No unique accepted chat connection matches ' + params.get('target_server') +
                '. Check Chat Settings, or choose the server using New conversation.');
        }
        return true;
    }
    function selectionOptions() {
        const node=$('server').value || state.node.node_id, recipient=$('recipient').value;
        const servers=[{node_id:state.node.node_id,name:state.node.name+' (this server)'},...state.peers.filter(p=>+p.enabled===1)];
        const serverOptions=servers.map(s=>[s.node_id,s.name]);
        if($('server').dataset.options!==JSON.stringify(serverOptions)) {
            $('server').replaceChildren(...serverOptions.map(([id,name])=>{const o=element('option',name);o.value=id;return o;}));
            $('server').dataset.options=JSON.stringify(serverOptions);
        }
        $('server').value=node;if(!$('server').value)$('server').value=state.node.node_id;
        const users=contacts($('server').value), userOptions=[['','Choose a user'],...users.map(u=>[String(u.id),u.name])];
        const signature=JSON.stringify([$('server').value,userOptions]);
        if($('recipient').dataset.options!==signature) {
            $('recipient').replaceChildren(...userOptions.map(([id,name])=>{const o=element('option',name);o.value=id;return o;}));
            $('recipient').dataset.options=signature;
        }
        $('recipient').value=users.some(u=>String(u.id)===recipient)?recipient:'';
        $('start-chat').disabled=!$('recipient').value;
        const peer=state.peers.find(p=>p.node_id===$('server').value);
        $('peer-status').textContent=!peer?'Enabled users with Chat permission on this server.':
            'Last contact: '+(+peer.last_seen?new Date(peer.last_seen*1000).toLocaleString():'waiting for connection')+
            (+peer.directory_updated?' · Users updated '+shortTime(+peer.directory_updated):' · Waiting for the user list');
        $('message').disabled=!canSend();updateComposer();
    }
    function choose(node,user,name) {
        showRequests(false);
        if(selected){drafts.set(key(selected),$('message').value);attachmentDrafts.set(key(selected),attachmentFile);}
        selected=user?{node,user:+user,name}:null;
        history=new Map();rendered='';hasOlder=false;
        $('conversation-title').textContent=selected?name:'Your conversations';
        $('conversation-subtitle').textContent=selected?serverName(node):'Choose a conversation or start a new chat.';
        $('conversation-avatar').textContent=selected?initials(name):'…';
        $('message').placeholder=selected?'Message '+name+'…':'Write a message…';
        $('message').value=drafts.get(key(selected))||'';attachmentFile=attachmentDrafts.get(key(selected))||null;$('attachment-input').value='';
        selectionOptions();renderMessages();renderConversations();refresh();
    }
    function serverLocation(node) {
        const location=state.server_locations?.[node];
        if(!location)return 'Location not set';
        return location.site;
    }
    function renderConversations() {
        const query=$('chat-search').value.trim().toLocaleLowerCase();
        const signature=JSON.stringify([state.conversations,state.unread,state.server_locations,state.peers.map(p=>[p.node_id,p.name]),key(selected),filter,query]);
        if(signature===conversationSignature)return;conversationSignature=signature;
        const seen=new Set(), nodes=[];
        for(const c of state.conversations) {
            const other=otherParticipant(c), id=key(other), local=other.node===state.node.node_id;
            if(seen.has(id))continue;seen.add(id);
            if((filter==='local'&&!local)||(filter==='remote'&&local))continue;
            if(query && !(other.name+' '+serverName(other.node)+' '+serverLocation(other.node)).toLocaleLowerCase().includes(query))continue;
            const unread=(state.unread||[]).some(row=>row.node===other.node&&+row.user===+other.user&&+row.count>0);
            const button=element('button',undefined,'contact'+(id===key(selected)?' active':'')+(unread?' unread':''));button.type='button';
            button.setAttribute('aria-label',other.name+' · '+serverName(other.node)+(unread?' · Unread messages':''));button.setAttribute('aria-current',id===key(selected)?'true':'false');
            const content=element('span',undefined,'contact-content'), top=element('span',undefined,'contact-top');
            top.append(element('strong',other.name));
            if(unread) {
                const dot=element('span',undefined,'unread-dot');dot.setAttribute('aria-hidden','true');dot.title='New messages';top.append(dot);
            }
            content.append(top,element('small',serverName(other.node),'contact-server'),element('small',serverLocation(other.node),'contact-location'));
            button.append(avatar(other.name,id),content);button.onclick=()=>choose(other.node,other.user,other.name);nodes.push(button);
        }
        $('conversations').replaceChildren(...(nodes.length?nodes:[element('p',query||filter!=='all'?'No conversations match.':'Start a new chat to begin a conversation.','muted list-empty')]));
    }
    function renderMessages() {
        const rows=[...history.values()].sort((a,b)=>+a.seq-+b.seq),signature=key(selected)+JSON.stringify(rows)+Math.floor((state?.server_time||0)/30);
        if(signature===rendered)return;rendered=signature;
        const box=$('messages'),atBottom=box.scrollHeight-box.scrollTop-box.clientHeight<100,nodes=[];
        let lastDate='';
        for(const m of rows) {
            const date=new Date(m.created_at*1000),day=date.toLocaleDateString([],{day:'numeric',month:'long',year:'numeric'});
            if(day!==lastDate) { nodes.push(element('div',date.toDateString()===new Date(state.server_time*1000).toDateString()?'Today':day,'day-divider'));lastDate=day; }
            const mine=m.source_node===state.node.node_id && +m.source_user===+state.me.id;
            const article=element('article',undefined,'message-row'+(mine?' mine':'')),content=element('div',undefined,'message-content');article.dataset.seq=m.seq;
            const meta=element('div',undefined,'message-meta'),time=element('time',date.toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'}));
            time.dateTime=date.toISOString();time.title=date.toLocaleString();meta.append(element('strong',mine?'You':m.source_name),time);
            const bubble=element('div',undefined,'message-bubble');
            content.append(meta,element('p',serverName(m.source_node),'message-server'),bubble);
            if(m.body)bubble.append(messageBody(m.body));
            if(m.attachment_name) {
                const link=element('button',undefined,'message-attachment');link.type='button';
                link.setAttribute('aria-label','Preview attachment: '+m.attachment_name);
                link.onclick=()=>previewAttachment(m.seq,m.attachment_name);
                link.append(statusIcon('file'),element('span',m.attachment_name),element('small',fileSize(+m.attachment_size)));bubble.append(link);
            }
            if(mine) {
                const unread=+m.read_at===0, delivered=m.status==='delivered',failed=m.status==='failed';
                const label=!unread?'Read':delivered?'Delivered':failed?'Not delivered':'Sent · awaiting delivery';
                const status=element('div',undefined,'message-status'+(!unread?' read':failed?' failed':''));status.setAttribute('aria-label',label);status.title=label;
                if(failed)status.append(element('span','Not delivered'));else status.append(statusIcon(delivered?'double':'single'));
                if(m.status==='queued' && m.transfer_progress!==null && m.transfer_progress!==undefined)status.append(element('span','Sending · '+m.transfer_progress+'%'));
                const waiting=m.status==='queued' && +state.server_time-(+m.created_at)>=60;
                if(waiting)status.append(element('span','Not delivered yet'));
                if(failed||waiting) {
                    const retry=element('button',undefined,'retry-message');retry.type='button';retry.title=m.error||'Retry delivery';retry.setAttribute('aria-label','Retry message');retry.append(statusIcon('retry'));
                    retry.onclick=async()=>{retry.disabled=true;error('');try{await request({action:'retry',id:m.message_id});await refresh();}catch(e){error(e.message);}finally{retry.disabled=false;}};status.append(retry);
                }
                bubble.append(status);
            }
            article.append(avatar(m.source_name,m.source_node+':'+m.source_user),content);nodes.push(article);
        }
        box.replaceChildren(...(nodes.length?nodes:[element('div',selected?'No messages yet. Say hello.':'Choose a conversation or use + to start a new chat.','empty')]));
        $('older').hidden=!hasOlder;if(atBottom)box.scrollTop=box.scrollHeight;scheduleRead();
    }
    let previewGeneration=0;
    async function previewAttachment(seq,name='Attachment') {
        const generation=++previewGeneration;
        $('attachment-preview-title').textContent=name;
        $('attachment-preview-info').textContent='';$('attachment-preview-body').replaceChildren();
        $('attachment-preview-status').textContent='Checking file…';
        $('attachment-preview-status').className='attachment-check';
        $('attachment-download').disabled=true;$('attachment-download-token').value='';
        if(!$('attachment-preview-dialog').open)$('attachment-preview-dialog').showModal();
        try {
            const result=await request(null,{preview_attachment:seq});
            if(generation!==previewGeneration||!$('attachment-preview-dialog').open)return;
            $('attachment-preview-title').textContent=result.filename;
            $('attachment-preview-info').textContent=fileSize(result.size)+(result.mime?' · '+result.mime:'');
            if(!result.allowed) {
                $('attachment-preview-status').textContent=result.reason;
                $('attachment-preview-status').className='attachment-check blocked';return;
            }
            $('attachment-preview-status').textContent='Basic file checks passed. Review the preview before saving.';
            if(result.kind==='image') {
                const img=element('img');img.alt='Attachment preview';img.src=result.image;$('attachment-preview-body').append(img);
            } else if(result.kind==='text') {
                $('attachment-preview-body').append(element('pre',result.text));
                if(result.truncated)$('attachment-preview-body').append(element('p','Preview shows the first 64 KiB.'));
            } else $('attachment-preview-body').append(element('p',result.preview_note));
            $('attachment-download-seq').value=seq;$('attachment-download-token').value=result.preview_token;
            $('attachment-download-csrf').value=token;$('attachment-download').disabled=false;
        }catch(e){if(generation===previewGeneration){$('attachment-preview-status').textContent=e.message;$('attachment-preview-status').className='attachment-check blocked';}}
    }
    function closeAttachmentPreview(){++previewGeneration;$('attachment-preview-dialog').close();$('attachment-preview-body').replaceChildren();$('attachment-download-token').value='';$('attachment-download').disabled=true;}
    $('close-attachment-preview').onclick=closeAttachmentPreview;
    $('cancel-attachment-preview').onclick=closeAttachmentPreview;
    $('attachment-preview-dialog').addEventListener('cancel',closeAttachmentPreview);
    $('attachment-download-form').action=location.pathname;
    $('attachment-download-form').onsubmit=()=>{setTimeout(()=>{$('attachment-download').disabled=true;},0);};
    function fileSize(size){return size>=1048576?(size/1048576).toFixed(1)+' MiB':size>=1024?(size/1024).toFixed(1)+' KiB':size+' bytes';}
    function statusIcon(type) {
        const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');svg.setAttribute('viewBox','0 0 24 20');svg.setAttribute('aria-hidden','true');
        const path=document.createElementNS(svg.namespaceURI,'path');
        path.setAttribute('d',type==='retry'?'M4 7a7 7 0 1 1-1 7M4 2v6h6':type==='file'?'M6 1h8l4 4v14H6zM14 1v5h4':type==='double'?'m2 10 4 4L16 4m-4 9 1 1L23 4':'m3 10 4 4L17 4');svg.append(path);return svg;
    }
    function scheduleRead(){clearTimeout(readTimer);readTimer=setTimeout(markVisibleRead,250);}
    async function markVisibleRead() {
        if(reading||requestsVisible||!selected||document.visibilityState!=='visible'||!document.hasFocus()||$('chatting').hidden||$('new-chat-dialog').open||$('alarm-dialog').open||$('attachment-preview-dialog').open)return;
        const box=$('messages').getBoundingClientRect(), ids=[];
        for(const article of $('messages').querySelectorAll('[data-seq]')) {
            const m=history.get(article.dataset.seq)||history.get(+article.dataset.seq);if(!m||+m.read_at>0||m.target_node!==state.node.node_id||+m.target_user!==+state.me.id)continue;
            const r=article.getBoundingClientRect();if(r.bottom>Math.max(box.top,0)+12 && r.top<Math.min(box.bottom,innerHeight)-12)ids.push(+m.seq);
        }
        if(!ids.length)return;const wanted={...selected};reading=true;
        try{await request({action:'read',node:wanted.node,user:wanted.user,sequences:JSON.stringify(ids)});
            if(key(wanted)===key(selected))for(const id of ids){const m=history.get(id)||history.get(String(id));if(m)m.read_at=state.server_time;}
        }catch(_){}finally{reading=false;}
    }
    function connectionRequests() {
        return (state.requests||[]).map(r=>({...r,status:+r.expires_at<=+state.server_time && ['pending','accepting','confirming'].includes(r.status)?'expired':r.status}));
    }
    const requestLabels={pending:'Pending',accepting:'Accepted · establishing connection',confirming:'Accepted · confirming connection',accepted:'Accepted',rejected:'Rejected',expired:'Expired'};
    function requestCard(r) {
        const labels=requestLabels;
        const row=element('div',undefined,'request-row'), details=element('div',undefined,'request-details');
        details.append(element('strong',r.name),element('p',r.address+':'+r.port+' · '+(labels[r.status]||r.status)));
        if(r.fingerprint) details.append(element('p','Public connection ID','muted'),element('code',r.node_id+':'+r.fingerprint));
        if(['pending','accepting','confirming'].includes(r.status))details.append(element('p','Expires '+new Date(r.expires_at*1000).toLocaleString(),'muted'));
        const metadata=element('dl',undefined,'request-metadata');
        for(const [label,value] of [['Direction',r.direction==='in'?'Incoming':'Sent'],['Requested',new Date(r.created_at*1000).toLocaleString()]])metadata.append(element('dt',label),element('dd',value));
        details.append(metadata);
        if(r.direction==='in' && r.status==='pending')details.append(element('p','Check the requesting server’s hostname and address before accepting.','request-verification'));
        row.append(details);
        if(r.direction==='in' && r.status==='pending') {
            const advanced=element('details',undefined,'request-endpoint');advanced.append(element('summary','Reply address (NAT or port forwarding)'));
            const addressLabel=element('label','Reachable IP address'), address=element('input');address.value=r.address;addressLabel.append(address);
            const portLabel=element('label','UDP port'), port=element('input');port.type='number';port.min='1024';port.max='65535';port.value=r.port;portLabel.append(port);
            advanced.append(addressLabel,portLabel);details.append(advanced);
            const actions=element('div',undefined,'request-actions');
            for(const [action,label] of [['accept_request','Accept'],['reject_request','Reject']]) {
                const button=element('button',label,action==='accept_request'?'primary':'');button.type='button';
                button.onclick=async()=>{actions.querySelectorAll('button').forEach(b=>b.disabled=true);error('');
                    try{await request({action,request_id:r.request_id,address:address.value,port:port.value});notice(action==='accept_request'?'Request accepted. Establishing the encrypted connection…':'Request rejected.');await refresh();}
                    catch(e){error(e.message);}finally{actions.querySelectorAll('button').forEach(b=>b.disabled=false);}};
                actions.append(button);
            } row.append(actions);
        }
        return row;
    }
    function showRequests(show) {
        if(!$('requests-workspace'))return;
        requestsVisible=show;
        $('requests-workspace').hidden=!show;$('conversation-pane').hidden=show;
        $('show-requests').setAttribute('aria-expanded',String(show));
        if(show)renderRequestInbox();else scheduleRead();
    }
    function renderRequestInbox() {
        if(!$('show-requests')||!state)return;
        const requests=connectionRequests(),count=requests.filter(r=>r.direction==='in'&&r.status==='pending').length;
        $('sidebar-request-count').textContent=String(count);$('sidebar-request-count').hidden=!count;
        $('show-requests').setAttribute('aria-label','Requests'+(count?' · '+count+' pending':''));
        const signature=JSON.stringify([requests,selectedRequest,requestDirection]);
        if(signature===requestSignature)return;requestSignature=signature;
        const visible=requests.filter(r=>r.direction===requestDirection);
        const rows=visible.map(r=>{
            const button=element('button',undefined,'request-contact'+(r.request_id===selectedRequest?' active':''));button.type='button';
            button.setAttribute('aria-label',r.name+' · '+requestLabels[r.status]);button.setAttribute('aria-pressed',String(r.request_id===selectedRequest));
            const content=element('span',undefined,'request-contact-content');content.append(element('strong',r.name),element('small',r.address+':'+r.port),element('small',requestLabels[r.status]));
            button.append(avatar(r.name,r.node_id),content);
            button.onclick=()=>{selectedRequest=r.request_id;renderRequestInbox();};return button;
        });
        $('request-inbox-list').replaceChildren(...(rows.length?rows:[element('p',requestDirection==='in'?'No incoming requests.':'No sent requests.','request-list-empty')]));
        const chosen=visible.find(r=>r.request_id===selectedRequest),detail=$('request-review-content');
        if(chosen) {
            const heading=element('header',undefined,'request-review-heading');heading.append(avatar(chosen.name,chosen.node_id),element('h2',chosen.name));
            detail.replaceChildren(heading,requestCard(chosen));
        } else {
            const empty=element('div',undefined,'request-empty');empty.append(element('h2','Select a request'),element('p','Review the server details before accepting or rejecting.'));detail.replaceChildren(empty);
        }
    }
    if($('show-requests')) {
        $('show-requests').onclick=()=>showRequests(!requestsVisible);
        document.querySelectorAll('[data-request-direction]').forEach(button=>button.onclick=()=>{
            requestDirection=button.dataset.requestDirection;selectedRequest='';
            document.querySelectorAll('[data-request-direction]').forEach(b=>b.setAttribute('aria-pressed',String(b===button)));renderRequestInbox();
        });
    }
    function renderPeers() {
        if (!$('peer-settings')) return;
        const requests=connectionRequests();
        const signature=JSON.stringify([state.peers.map(p=>[p.node_id,p.name,p.address,p.port,p.enabled]),requests]);
        if(signature===settingsSignature)return;settingsSignature=signature;
        const rows=state.peers.map(p=>{
            const row=element('div',undefined,'peer-row');
            row.append(element('span',p.name+' · '+p.address+':'+p.port+' · '+(+p.enabled?'Connected':'Disabled')));
            if (+p.enabled) { const b=element('button','Disable'); b.type='button'; b.onclick=async()=>{
                b.disabled=true;error('');
                try{await request({action:'disable_peer',node_id:p.node_id}); notice('Connection disabled.'); await refresh();}catch(e){error(e.message);}finally{b.disabled=false;}
            };row.append(b); } return row;
        });
        $('peer-settings').replaceChildren(...(rows.length?rows:[element('p','No connected servers yet. Send a request to connect.','muted')]));
        const outgoing=requests.filter(r=>r.direction==='out').map(requestCard);
        $('outgoing-requests').replaceChildren(...(outgoing.length?outgoing:[element('p','No outgoing requests.','muted')]));
    }
    async function refresh() {
        if(refreshing)return; refreshing=true;
        const wanted=selected ? {...selected}:null;
        try {
            const next=await request(null,wanted?{node:wanted.node,user:wanted.user}:{});
            if(!next.node)throw Error('Chat session is unavailable. Reload and sign in.');
            state=next;
            if(!preferenceKey) {
                preferenceKey='icct-chat-prefs:'+state.node.node_id+':'+state.me.id;
                let prefs={};try{prefs=JSON.parse(localStorage.getItem(preferenceKey)||'{}')||{};}catch(_){}
                enterToSend=prefs.enter!==false;$('enter-pref').checked=enterToSend;$('compact-pref').checked=prefs.compact===true;
                document.body.classList.toggle('chat-compact',prefs.compact===true);
                $('my-avatar').textContent=initials(state.me.username);
            }
            // Heartbeats and this timestamp share the VM clock; browser/VM clocks can differ after suspend.
            const heartbeatAge=+state.server_time-(+state.node.heartbeat);
            const alive=+state.node.heartbeat>0 && heartbeatAge>=0 && heartbeatAge<10;
            $('worker-status').textContent=alive?'UDP service running':'UDP service stopped · local chat available';
            $('worker-status').className='badge '+(alive?'online':'offline');
            $('my-location').textContent=serverLocation(state.node.node_id);
            selectionOptions();renderConversations();renderPeers();renderRequestInbox();
            if(initialSelection) {initialSelection=false;const attachment=new URL(location.href).searchParams.get('preview_attachment');if(attachment)previewAttachment(attachment);else openDashboardTarget();}
            if(wanted && key(wanted)===key(selected)) {
                if(!history.size)hasOlder=next.messages.length===100;
                for(const m of next.messages)history.set(m.seq,m);
                renderMessages();scheduleRead();
            }
        }catch(e){error(e.message);}finally{refreshing=false;if(key(wanted)!==key(selected))refresh();}
    }
    function updateComposer(){
        $('message').style.height='auto';$('message').style.height=Math.min(144,Math.max(42,$('message').scrollHeight))+'px';
        $('send').disabled=busy || !canSend() || (!$('message').value.trim()&&!attachmentFile);
        $('attach').disabled=busy||!canSend();$('attach').title=state?'Attach file (up to '+fileSize(state.upload_limit)+')':'Attach file';
        $('share-alarm').disabled=busy||!canSend();
        $('attachment-draft').hidden=!attachmentFile;$('attachment-filename').textContent=attachmentFile?attachmentFile.name+' · '+fileSize(attachmentFile.size):'';
    }
    $('attach').onclick=()=>$('attachment-input').click();
    $('attachment-input').onchange=()=>{const file=$('attachment-input').files[0];if(file&&file.size>state.upload_limit){error('This server accepts attachments up to '+fileSize(state.upload_limit)+'.');$('attachment-input').value='';return;}attachmentFile=file||null;updateComposer();};
    $('remove-attachment').onclick=()=>{attachmentFile=null;$('attachment-input').value='';updateComposer();};
    function alarmLink(alarm) {
        const url=new URL('alarms/controllers/alarms.php',document.baseURI);
        url.searchParams.set('view',alarm.alarm_key);return url.href;
    }
    function alarmWorkflow(alarm) {
        const lines=['Ticket: '+(+alarm.escalated?'Raised · '+(alarm.ticket_state||'Open'):'Not raised')];
        if(+alarm.escalated && alarm.ticket_details) {
            if(alarm.ticket_details.name)lines.push('Ticket name: '+alarm.ticket_details.name);
            if(alarm.ticket_details.severity)lines.push('Ticket priority: '+alarm.ticket_details.severity);
        }
        const detail=(title,event)=>{
            lines.push(title+': '+(event?event.actor+' · '+event.at:'Details unavailable'));
            if(event?.note)lines.push(title+' remarks: '+event.note);
        };
        if(+alarm.escalated)detail('Escalated',alarm.escalation);
        if(+alarm.acknowledged)detail('Acknowledged',alarm.acknowledgement);
        else lines.push('Acknowledgement: Not acknowledged');
        return lines;
    }
    function messageBody(text) {
        const body=element('p',undefined,'message-body');
        // Link only explicit HTTP(S) addresses, while keeping all message content as text.
        let end=0;
        for(const match of text.matchAll(/https?:\/\/[^\s<>"']+/g)) {
            body.append(document.createTextNode(text.slice(end,match.index)));
            const link=element('a',match[0]);link.href=match[0];link.target='_blank';link.rel='noopener noreferrer';body.append(link);
            end=match.index+match[0].length;
        }
        body.append(document.createTextNode(text.slice(end)));return body;
    }
    function renderAlarms() {
        const query=$('alarm-search').value.trim().toLocaleLowerCase();
        const severityFilter=$('alarm-severity').value, levels=['Critical','Major','Minor','Warning','Information'];
        const rows=alarmRows.filter(a=>(!severityFilter||a.severity===severityFilter)&&[a.name,a.description,a.severity,a.source,a.state,...alarmWorkflow(a)].join(' ').toLocaleLowerCase().includes(query));
        const rank=a=>levels.includes(a.severity)?levels.indexOf(a.severity):levels.length;
        rows.sort((a,b)=>rank(a)-rank(b)||String(a.name).localeCompare(String(b.name)));
        $('alarm-result-count').textContent=$('alarm-device').value?rows.length+' of '+alarmRows.length+' alarms':'Device alarms';
        const nodes=[];let previousSeverity;
        for(const a of rows){
            if(a.severity!==previousSeverity){
                const heading=element('h3',undefined,'alarm-group-heading');
                heading.append(element('span',a.severity||'Unknown'),element('span',String(rows.filter(row=>row.severity===a.severity).length),'alarm-group-count'));
                nodes.push(heading);previousSeverity=a.severity;
            }
            const label=element('label',undefined,'alarm-choice'),check=element('input'),details=element('span',undefined,'alarm-choice-details');
            check.type='checkbox';check.checked=alarmSelection.has(a.alarm_key);check.setAttribute('aria-label','Select alarm: '+a.name);
            check.onchange=()=>{check.checked?alarmSelection.add(a.alarm_key):alarmSelection.delete(a.alarm_key);updateAlarmSelection();};
            const tags=element('span',undefined,'alarm-tags'),severity=String(a.severity||'Unknown');
            tags.append(element('span',severity,'alarm-severity severity-'+severity.toLowerCase().replace(/[^a-z]/g,'')),element('span',a.state),element('span',a.source));
            details.append(element('strong',a.name),tags,element('small',a.description||'No description'));
            const workflow=element('span',undefined,'alarm-workflow');
            for(const line of alarmWorkflow(a))workflow.append(element('small',line));
            if(+a.escalated||+a.acknowledged) {
                const link=element('a','View alarm details');link.href=alarmLink(a);link.target='_blank';link.rel='noopener noreferrer';
                link.onclick=e=>e.stopPropagation();workflow.append(link);
            }
            details.append(workflow);label.append(check,details);nodes.push(label);
        }
        if(!rows.length)nodes.push(element('p',$('alarm-device').value?(alarmRows.length?'No alarms match these filters. Try another severity, ticket filter or search.':'No alarms found for this device and ticket filter.'):'Choose a device to browse its alarms.','alarm-empty'));
        $('alarm-list').replaceChildren(...nodes);
        updateAlarmSelection();
    }
    function updateAlarmSelection(){
        $('alarm-selected').textContent=alarmSelection.size+' selected';$('add-alarms').disabled=!alarmSelection.size||alarmDestination!==key(selected);
    }
    async function loadAlarms() {
        const generation=++alarmLoad,device=$('alarm-device').value;
        alarmRows=[];alarmSelection.clear();$('alarm-list').replaceChildren(element('p','Loading alarms…','alarm-empty'));$('alarm-result-count').textContent='Device alarms';updateAlarmSelection();$('alarm-feedback').textContent='';
        try{
            const data=await request(null,{alarms:1,device:device||0,alarm_ticket:$('alarm-ticket').value});
            if(generation!==alarmLoad||!$('alarm-dialog').open)return;
            alarmDevices=data.devices;
            $('alarm-device').replaceChildren(...[element('option','Choose a device'),...alarmDevices.map(d=>{const option=element('option',d.name+' · '+d.address);option.value=d.id;return option;})]);
            $('alarm-device').options[0].value='';$('alarm-device').value=device;
            alarmRows=data.alarms;
            $('alarm-feedback').textContent=data.truncated?'Showing the latest 500 alarms.':device?state.node.name:alarmDevices.length?'':'No devices available';
            renderAlarms();
        }catch(e){if(generation===alarmLoad){$('alarm-feedback').textContent=e.message;alarmRows=[];renderAlarms();}}
    }
    $('share-alarm').onclick=()=>{if(!canSend())return;alarmDestination=key(selected);$('alarm-device').value='';$('alarm-ticket').value='All';$('alarm-severity').value='';$('alarm-search').value='';$('alarm-dialog').showModal();loadAlarms();};
    function closeAlarm(){++alarmLoad;$('alarm-dialog').close();$('share-alarm').focus();}
    $('close-alarm').onclick=closeAlarm;$('cancel-alarm').onclick=closeAlarm;
    $('alarm-dialog').addEventListener('cancel',()=>{++alarmLoad;});
    $('alarm-device').onchange=loadAlarms;$('alarm-ticket').onchange=loadAlarms;$('alarm-search').oninput=renderAlarms;$('alarm-severity').onchange=renderAlarms;
    $('add-alarms').onclick=()=>{
        if(alarmDestination!==key(selected)||!canSend())return;
        const device=alarmDevices.find(d=>String(d.id)===$('alarm-device').value),chosen=alarmRows.filter(a=>alarmSelection.has(a.alarm_key));
        if(!device||!chosen.length)return;
        const snapshot=['Device alarms — '+device.name,'Address: '+device.address,'Server: '+state.node.name,'Shared snapshot: '+new Date().toLocaleString(),
            ...chosen.map(a=>'\n['+a.severity+' · '+a.state+'] '+a.name+'\n'+(a.description||'')+'\nSource: '+a.source+'\n'+alarmWorkflow(a).join('\n')+((+a.escalated||+a.acknowledged)?'\nAlarm details: '+alarmLink(a):'')+'\nFirst seen: '+a.first_seen+'\nLast seen: '+a.last_seen)].join('\n');
        $('message').value=[$('message').value.trimEnd(),snapshot].filter(Boolean).join('\n\n');
        drafts.set(key(selected),$('message').value);closeAlarm();updateComposer();$('message').focus();
    };
    $('messages').addEventListener('scroll',scheduleRead);window.addEventListener('focus',scheduleRead);document.addEventListener('visibilitychange',scheduleRead);
    $('chat-search').oninput=renderConversations;
    for(const button of document.querySelectorAll('[data-filter]'))button.onclick=()=>{
        filter=button.dataset.filter;for(const b of document.querySelectorAll('[data-filter]'))b.setAttribute('aria-pressed',String(b===button));renderConversations();
    };
    $('new-chat').onclick=()=>{if(!state)return;selectionOptions();$('new-chat-dialog').showModal();$('server').focus();};
    $('close-new-chat').onclick=()=>$('new-chat-dialog').close();
    $('server').onchange=()=>{$('recipient').value='';selectionOptions();};
    $('recipient').onchange=()=>{$('start-chat').disabled=!$('recipient').value;};
    $('new-chat-form').onsubmit=e=>{e.preventDefault();if(!$('recipient').value)return;
        choose($('server').value,$('recipient').value,$('recipient').selectedOptions[0].textContent);$('new-chat-dialog').close();$('message').focus();};
    function savePreferences() {enterToSend=$('enter-pref').checked;document.body.classList.toggle('chat-compact',$('compact-pref').checked);
        try{if(preferenceKey)localStorage.setItem(preferenceKey,JSON.stringify({enter:enterToSend,compact:$('compact-pref').checked}));}catch(_){}updateComposer();}
    $('enter-pref').onchange=savePreferences;$('compact-pref').onchange=savePreferences;
    $('message').addEventListener('input',updateComposer);
    $('message').addEventListener('keydown',e=>{if(enterToSend&&e.key==='Enter'&&!e.shiftKey&&!e.isComposing){e.preventDefault();if(!$('send').disabled)$('message-form').requestSubmit();}});
    $('message-form').onsubmit=async e=>{
        e.preventDefault();if(busy||!canSend())return;
        const destination={...selected},body=$('message').value,file=attachmentFile;
        if(!body.trim()&&!file)return;
        if(!pending||pending.body!==body||pending.file!==file||key(pending)!==key(destination)){
            const bytes=crypto.getRandomValues(new Uint8Array(16));pending={...destination,body,file,id:Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('')};
        }
        busy=true;updateComposer();error('');
        try{await request({action:'send',node:destination.node,user:destination.user,body,id:pending.id,...(file?{attachment:file}:{})});
            if(key(selected)===key(destination)&&$('message').value===body){$('message').value='';attachmentFile=null;$('attachment-input').value='';}
            drafts.delete(key(destination));attachmentDrafts.delete(key(destination));pending=null;await refresh();
        }catch(e){error(e.message);}finally{busy=false;updateComposer();}
    };
    $('older').onclick=async()=>{
        const wanted={...selected},before=Math.min(...[...history.values()].map(m=>+m.seq));
        try{const result=await request(null,{node:wanted.node,user:wanted.user,before});
            if(key(wanted)!==key(selected))return;
            hasOlder=result.messages.length===100;for(const m of result.messages)history.set(m.seq,m);renderMessages();
        }catch(e){error(e.message);}
    };
    const tabs=[$('tab-chatting'),$('tab-settings')];
    function activateTab(tab, focus=false) {
        for(const t of tabs) { const active=t===tab;t.setAttribute('aria-selected',String(active));t.tabIndex=active?0:-1;$(t.getAttribute('aria-controls')).hidden=!active; }
        if(focus)tab.focus();
        historyReplace(tab===tabs[1]?'#settings':'#chatting');scheduleRead();
    }
    function historyReplace(hash) { window.history.replaceState(null,'',location.pathname+location.search+hash); }
    for(const tab of tabs) {
        tab.onclick=()=>activateTab(tab);
        tab.onkeydown=e=>{let index=tabs.indexOf(tab);if(e.key==='ArrowRight'||e.key==='ArrowLeft')index=1-index;else if(e.key==='Home')index=0;else if(e.key==='End')index=1;else return;e.preventDefault();activateTab(tabs[index],true);};
    }
    activateTab(location.hash==='#settings'?tabs[1]:tabs[0]);
    if($('peer-form')) {
        $('peer-form').onsubmit=async e=>{e.preventDefault();error('');notice('');const button=e.target.querySelector('button[type="submit"]');button.disabled=true;
            try{await request({action:'request',...Object.fromEntries(new FormData(e.target))});
                e.target.reset();notice('Request sent. Waiting for the other server’s administrator to accept.');await refresh();
            }catch(e){error(e.message);}finally{button.disabled=false;}};
    }
    refresh();setInterval(refresh,3000);
})();
