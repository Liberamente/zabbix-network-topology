// Generic IF-MIB inventory. Ordering is not a physical connector layout.
import { el, fmt } from './utils.js';
import { t } from './i18n.js';
import { fetchJson } from './http.js';

export function inventoryUrl(dataUrl, hostid, origin) {
    if (!dataUrl || !/^[1-9][0-9]*$/.test(String(hostid))) return null;
    const url = new URL(dataUrl, origin);
    if (url.origin !== new URL(origin).origin ||
        url.searchParams.get('action') !== 'network.topology.data') return null;
    url.searchParams.set('port_inventory_hostid', String(hostid));
    return url.href;
}

export function portValue(port, key) {
    const field = port.fields && port.fields[key];
    const value = field && field.value;
    return value == null || value === '' ? null : value;
}

const kinds = ['ethernet_candidate', 'wireless', 'aggregation', 'vlan', 'logical', 'unknown'];
const kindKeys = ['faceplate.ethernet', 'faceplate.wireless', 'faceplate.lag', 'faceplate.vlan',
    'faceplate.logical', 'faceplate.unknown'];
const stateKeys = ['faceplate.missing', 'faceplate.up', 'faceplate.down',
    'faceplate.testing', 'faceplate.unknown', 'faceplate.dormant',
    'faceplate.not_present', 'faceplate.lower_down'];

function valueLabel(value, rate) {
    if (value == null) return t('faceplate.missing');
    if (rate === 'bps') return value === 0 ? '0 bps' : fmt(value);
    return String(value) + (rate === 'ps' ? ' /s' : '');
}

function line(parent, label, value) {
    const row = el('div', 'display:flex;justify-content:space-between;gap:8px;overflow-wrap:anywhere');
    row.appendChild(el('span', 'color:var(--nt-muted)', label));
    row.appendChild(el('span', 'text-align:right;color:var(--nt-text)', value));
    parent.appendChild(row);
}

export function portState(admin, oper) {
    if (admin === 2) return 'disabled';
    if (oper === 1) return 'up';
    if (oper === 2) return 'down';
    return 'unknown';
}
const stateColors={up:'#239b56',down:'#778493',unknown:'#b8860b',disabled:'#64748b'};
function stateMarker(admin,oper,label) {
    const key=portState(admin,oper);
    const marker=el('span','display:inline-flex;align-items:center;gap:4px;white-space:normal');
    const led=el('span','display:inline-block;flex:none;width:8px;height:8px;border-radius:50%;background:'+stateColors[key]+';border:1px solid currentColor');
    led.setAttribute('aria-hidden','true');
    marker.appendChild(led);marker.appendChild(el('span','',label));
    return marker;
}
function portCard(port, labels) {
    const card = el('details', 'border:1px solid var(--nt-line);border-radius:4px;padding:5px;background:var(--nt-surface-2);font-size:11px;min-width:0');
    const oper = portValue(port, 'oper_status');
    const admin = portValue(port, 'admin_status');
    const state = t(stateKeys[oper] || 'faceplate.missing');
    const name = portValue(port, 'if_name') || portValue(port, 'if_descr') || t('faceplate.missing');
    card.appendChild(el('summary', 'cursor:pointer;overflow-wrap:anywhere;color:var(--nt-text);font-weight:600',
        name + ' · #' + String(port.ifindex) + ' · ' + state));
    line(card, t('faceplate.admin'), t(stateKeys[admin] || 'faceplate.missing'));
    line(card, t('faceplate.oper'), state);
    line(card, t('faceplate.alias'), valueLabel(portValue(port, 'if_alias')));
    line(card, t('faceplate.speed'), valueLabel(portValue(port, 'speed_bps'), 'bps'));
    [['in_bps','faceplate.in','bps'],['out_bps','faceplate.out','bps'],
        ['in_errors_ps','faceplate.in_errors','ps'],['out_errors_ps','faceplate.out_errors','ps'],
        ['in_discards_ps','faceplate.in_discards','ps'],['out_discards_ps','faceplate.out_discards','ps']]
        .forEach(([key,label,unit]) => line(card,t(label),valueLabel(portValue(port,key),unit)));
    if (Array.isArray(port.members) && port.members.length) line(card,t('faceplate.members'),port.members.map(String).join(', '));
    else if (port.kind === 'aggregation') line(card,t('faceplate.members'),t('faceplate.members_unknown'));
    if (port.aggregation_ifindex) line(card,t('faceplate.parent_lag'),'#' + String(port.aggregation_ifindex));
    if (port.membership_evidence && port.membership_evidence.key) line(card,t('faceplate.evidence'),t(String(port.membership_evidence.key)));
    card.appendChild(el('div', 'font-weight:600;margin-top:5px', t('faceplate.neighbors')));
    const neighbors = Array.isArray(port.neighbors) ? port.neighbors : [];
    if (!neighbors.length) card.appendChild(el('div', 'color:var(--nt-muted)', t('faceplate.no_neighbors')));
    neighbors.forEach(n => {
        const name = labels.get(String(n.hostid)) || String(n.hostid);
        const item = el('div', 'border-top:1px solid var(--nt-line);padding:3px 0;overflow-wrap:anywhere');
        item.appendChild(el('div', '', name));
        line(item, t('faceplate.evidence'), t(n.edge_confirmed === true ? 'faceplate.confirmed' : 'faceplate.unconfirmed'));
        line(item, t('faceplate.sources'), Array.isArray(n.sources) ? n.sources.join(', ') : t('faceplate.missing'));
        line(item, t('faceplate.confidence'), valueLabel(n.confidence));
        line(item, t('faceplate.mapping'), n.port_mapping === 'explicit_lldp_local_name' ? 'LLDP → ifName' : 'ifName');
        if (n.shared_port) item.appendChild(el('div', 'color:var(--nt-muted)', t('faceplate.shared')));
        card.appendChild(item);
    });
    return card;
}


/** Validate server-supplied geometry and references before rendering any slot. */
export function physicalSlots(layout, ports) {
    if (!layout || !Array.isArray(layout.slots) || !layout.slots.length || layout.slots.length > 96) return null;
    const byIndex = new Map();
    for (const p of ports) {
        if (!p || typeof p.ifindex !== 'string' || !/^[1-9][0-9]*$/.test(p.ifindex) || byIndex.has(p.ifindex)) return null;
        byIndex.set(p.ifindex,p);
    }
    const ids = new Set(), positions = new Set(), used = new Set();
    const slots = [];
    for (const s of layout.slots) {
        if (!s || typeof s.id !== 'string' || !s.id || ids.has(s.id) ||
            !['rj45','sfp','sfp+','combo'].includes(s.connector) ||
            !Number.isInteger(s.row) || s.row < 0 || s.row > 7 ||
            !Number.isInteger(s.column) || s.column < 0 || s.column > 95) return null;
        const pos = s.row + ':' + s.column;
        if (positions.has(pos)) return null;
        ids.add(s.id);
        positions.add(pos);
        let port = null;
        if (s.ifindex !== null) {
            if (typeof s.ifindex !== 'string' || used.has(s.ifindex) || !byIndex.has(s.ifindex)) return null;
            port = byIndex.get(s.ifindex);
            if (port.kind !== 'ethernet_candidate') return null;
            used.add(s.ifindex);
        }
        const nominal = s.nominal_mbps == null ? null : s.nominal_mbps;
        if (nominal !== null && ![10,100,1000,2500,5000,10000,25000,40000,50000,100000,200000,400000,800000].includes(nominal)) return null;
        slots.push({id:s.id,connector:s.connector,row:s.row,column:s.column,port,nominal_mbps:nominal});
    }
    return slots;
}

/** Original schematic connector artwork. No HTML strings or external images. */
function svgNode(tag, attrs) {
    const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
    Object.entries(attrs).forEach(([key,value]) => node.setAttribute(key,String(value)));
    return node;
}

export function connectorGraphic(kind) {
    if (!['rj45','sfp','sfp+','combo'].includes(kind)) return null;
    const svg = svgNode('svg',{viewBox:kind === 'combo' ? '0 0 80 32' : '0 0 40 32',
        width:kind === 'combo' ? 80 : 40,height:32,'aria-hidden':'true',focusable:'false'});
    function draw(connector, x) {
        const g = svgNode('g',{transform:'translate(' + x + ' 0)'});
        g.appendChild(svgNode('rect',{x:2,y:2,width:36,height:28,rx:2,fill:'#242a30',stroke:'#9ba3ab'}));
        if (connector === 'rj45') {
            g.appendChild(svgNode('path',{d:'M7 7 H33 V20 H26 V26 H14 V20 H7 Z',fill:'#11161b',stroke:'#737e88'}));
            for (let i=0;i<8;i++) {
                g.appendChild(svgNode('path',{d:'M' + (10+i*2.8) + ' 8 v6',stroke:'#c8ab67','stroke-width':1.4}));
            }
        } else {
            g.appendChild(svgNode('rect',{x:6,y:8,width:28,height:16,rx:1,fill:'#11161b',stroke:'#b1bac3'}));
            g.appendChild(svgNode('rect',{x:10,y:12,width:20,height:8,fill:'#515c66'}));
        }
        svg.appendChild(g);
    }
    if (kind === 'combo') { draw('rj45',0); draw('sfp',40); }
    else draw(kind,0);
    return svg;
}

function renderPhysical(layout, ports, labels) {
    const slots = physicalSlots(layout, ports);
    if (!slots) return null;
    const root = el('div','margin:8px 0;border:1px solid var(--nt-line);border-radius:5px;padding:6px');
    root.appendChild(el('div','font-weight:600;margin-bottom:5px',t(layout.validated === true ? 'faceplate.physical' : 'faceplate.provisional')));
    const recognition = layout.recognition === 'host_tag' ? t('faceplate.recognition_tag') :
        ['snmp','snmp_sysdescr'].includes(layout.recognition) ? t('faceplate.recognition_snmp') : t('faceplate.recognition_unknown');
    root.appendChild(el('div','font-size:11px;color:var(--nt-muted)',recognition));
    const identity = layout.identity || {};
    root.appendChild(el('div','font-size:11px;overflow-wrap:anywhere', [identity.vendor,identity.model,identity.revision].filter(v => typeof v === 'string').join(' ')));
    if (typeof layout.source === 'string') root.appendChild(el('div','font-size:10px;color:var(--nt-muted);overflow-wrap:anywhere',layout.source));
    const scroll = el('div','overflow-x:auto;overflow-y:hidden;height:auto;max-height:none;padding:10px;background:#242a30;border-radius:5px');
    const columns = Math.max(...slots.map(s=>s.column)) + 1;
    const minWidth = columns * 68 + (columns - 1) * 4;
    const maxWidth = columns * 96 + (columns - 1) * 4;
    const grid = el('div','display:grid;grid-auto-columns:minmax(0,1fr);grid-auto-rows:max-content;gap:4px;width:min(100%,' + maxWidth + 'px);min-width:' + minWidth + 'px;align-items:stretch');
    const detail = el('div','margin-top:5px');
    detail.setAttribute('aria-live','polite');
    const buttons=[];
    slots.forEach(s => {
        const p = s.port;
        const admin = p ? portValue(p,'admin_status') : null;
        const oper = p ? portValue(p,'oper_status') : null;
        const state = !p ? t('faceplate.unmonitored') : admin === 2 ? t('faceplate.admin_disabled') : t(stateKeys[oper] || 'faceplate.missing');
        const b = el('button','display:flex;flex-direction:column;align-items:center;justify-content:flex-start;box-sizing:border-box;min-width:0;min-height:76px;height:auto;max-height:none;line-height:1.25;white-space:normal;overflow:visible;padding:4px 2px;border:1px solid #718096;border-radius:4px;background:#303842;color:#f8fafc;font-size:10px;overflow-wrap:anywhere',s.id + ' · ' + (s.connector === 'combo' ? 'RJ45 / SFP' : s.connector.toUpperCase()));
        b.type = 'button';
        b.style.gridRow = String(s.row+1);
        b.style.gridColumn = String(s.column+1);
        b.style.borderStyle = p ? 'solid' : 'dashed';
        const graphic = connectorGraphic(s.connector);
        if (graphic) {
            graphic.style.display = 'block';
            graphic.style.margin = '2px auto';
            graphic.style.maxWidth = '100%';
            b.appendChild(graphic);
        }
        if (s.nominal_mbps !== null) {
            const capacity = s.nominal_mbps >= 1000 ? (s.nominal_mbps / 1000) + ' Gbit/s' : s.nominal_mbps + ' Mbit/s';
            const capacityLabel = t('faceplate.nominal_capacity') + ': ' + capacity;
            const capacityNode = el('div','font-size:10px;color:#cbd5e1',capacity);
            capacityNode.setAttribute('title',capacityLabel);
            capacityNode.setAttribute('aria-label',capacityLabel);
            b.appendChild(capacityNode);
        }
        const marker = stateMarker(admin,oper,state);
        b.appendChild(marker);
        if (s.connector === 'combo') {
            b.appendChild(el('div','font-size:10px;color:#cbd5e1;max-width:100px',t('faceplate.combo_shared')));
        }
        b.disabled = !p;
        b.setAttribute('aria-pressed','false');buttons.push(b);
        if (p) b.addEventListener('click',() => {
            buttons.forEach(other=>{other.setAttribute('aria-pressed',String(other===b));other.style.outline=other===b?'2px solid #60a5fa':'none';});
            const card = portCard(p,labels);
            card.open = true;
            if (s.nominal_mbps !== null) {
                const capacity = s.nominal_mbps >= 1000 ? (s.nominal_mbps / 1000) + ' Gbit/s' : s.nominal_mbps + ' Mbit/s';
                detail.replaceChildren(el('div','font-size:11px;color:var(--nt-muted);margin-bottom:4px',t('faceplate.nominal_capacity') + ': ' + capacity),card);
            } else detail.replaceChildren(card);
        });
        grid.appendChild(b);
    });
    scroll.appendChild(grid);
    root.appendChild(scroll);
    const legend=el('div','display:flex;flex-wrap:wrap;gap:14px;padding:8px 0');
    [[1,1,'faceplate.up'],[1,2,'faceplate.down'],[null,null,'faceplate.missing'],[2,null,'faceplate.admin_disabled']].forEach(([a,o,k])=>legend.appendChild(stateMarker(a,o,t(k))));
    legend.appendChild(el('span','font-size:11px;color:var(--nt-muted)',t('faceplate.nominal_capacity')));
    root.appendChild(legend);root.appendChild(detail);
    return root;
}

/** Logical inventory only: no inferred connector, geometry or membership. */
export function genericPorts(ports) {
    return ports.filter(p => p && p.kind === 'ethernet_candidate').slice().sort((a,b) =>
        String(portValue(a,'if_name') || portValue(a,'if_descr') || a.ifindex).localeCompare(
            String(portValue(b,'if_name') || portValue(b,'if_descr') || b.ifindex),undefined,{numeric:true})
        || String(a.ifindex).localeCompare(String(b.ifindex),undefined,{numeric:true}));
}

export function renderGeneric(ports, labels) {
    const candidates = genericPorts(ports);
    const aggregations = ports.filter(p => p && p.kind === 'aggregation');
    const wireless = ports.filter(p => p && p.kind === 'wireless');
    if (!candidates.length && !wireless.length && !aggregations.length) return null;
    const root = el('div','margin:8px 0;border:1px solid var(--nt-line);border-radius:5px;padding:8px');
    root.appendChild(el('div','font-weight:600;margin-bottom:5px',t('faceplate.generic_title')));
    root.appendChild(el('div','font-size:11px;color:var(--nt-muted);margin-bottom:8px',t('faceplate.generic_hint')));
    const counts = {up:0,down:0,disabled:0,unknown:0};
    [...candidates, ...wireless].forEach(p => counts[portState(portValue(p,'admin_status'),portValue(p,'oper_status'))]++);
    const legend = el('div','display:flex;flex-wrap:wrap;gap:14px;padding:8px 0');
    [[1,1,'faceplate.up','up'],[1,2,'faceplate.down','down'],[2,null,'faceplate.admin_disabled','disabled'],[null,null,'faceplate.unknown','unknown']].forEach(([a,o,k,state]) =>
        legend.appendChild(stateMarker(a,o,t(k)+' ('+counts[state]+')')));
    root.appendChild(legend);
    const detail = el('div','margin-top:8px');
    detail.setAttribute('aria-live','polite');
    const buttons = [];
    function renderGroup(list, label, neutral) {
        if (!list.length) return;
        root.appendChild(el('div','font-weight:600;margin:8px 0 4px',t(label)+' ('+list.length+')'));
        const grid = el('div','display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,132px),1fr));grid-auto-rows:auto;align-items:stretch;gap:8px;min-height:0;height:auto;max-height:none;overflow:visible;padding:8px;background:var(--nt-surface-2);border-radius:5px');
        list.forEach(p => {
            const admin = portValue(p,'admin_status'), oper = portValue(p,'oper_status');
            const state = admin === 2 ? t('faceplate.admin_disabled') : t(stateKeys[oper] || 'faceplate.missing');
            const name = portValue(p,'if_name') || portValue(p,'if_descr') || t('faceplate.missing');
            const b = el('button','display:flex;flex-direction:column;align-items:center;justify-content:flex-start;box-sizing:border-box;gap:5px;width:100%;min-width:0;min-height:92px;height:auto;max-height:none;line-height:1.35;white-space:normal;overflow:visible;overflow-wrap:anywhere;padding:8px 6px;border:1px solid var(--nt-line);border-radius:4px;background:var(--nt-surface);color:var(--nt-text);font-size:11px');
            b.type = 'button';
            b.setAttribute('aria-pressed','false');
            buttons.push(b);
            b.appendChild(el('span','display:block;flex:none;width:100%;min-width:0;white-space:normal;overflow-wrap:anywhere;text-align:center;font-weight:600',String(name)));
            b.appendChild(el('span','display:block;flex:none;font-size:10px;color:var(--nt-muted)','#'+String(p.ifindex)));
            if (p.kind === 'wireless') {
                const symbol = el('span','font-size:18px;line-height:20px;opacity:.65','⌁');
                symbol.setAttribute('aria-hidden','true');
                b.appendChild(symbol);
            } else if (neutral) {
                const symbol = el('span','display:block;flex:none;box-sizing:border-box;width:28px;height:20px;min-height:20px;border:2px solid currentColor;border-radius:4px;opacity:.65');
                symbol.setAttribute('aria-hidden','true');
                b.appendChild(symbol);
            }
            b.appendChild(stateMarker(admin,oper,state));
            if (neutral && p.aggregation_ifindex) b.appendChild(el('span','font-size:10px',t('faceplate.parent_lag')+' #'+String(p.aggregation_ifindex)));
            if (!neutral) b.appendChild(el('span','display:block;flex:none;width:100%;white-space:normal;overflow-wrap:anywhere;font-size:10px',Array.isArray(p.members)&&p.members.length ? t('faceplate.members')+': '+p.members.map(String).join(', ') : t('faceplate.members_unknown')));
            b.addEventListener('click',()=>{
                buttons.forEach(other=>{other.setAttribute('aria-pressed',String(other===b));other.style.outline=other===b?'2px solid #60a5fa':'none';});
                const card = portCard(p,labels);
                card.open = true;
                detail.replaceChildren(card);
            });
            grid.appendChild(b);
        });
        root.appendChild(grid);
    }
    renderGroup(candidates,'faceplate.ethernet',true);
    renderGroup(wireless,'faceplate.wireless',true);
    renderGroup(aggregations,'faceplate.lag',false);
    root.appendChild(detail);
    return root;
}

/** Filter only the already authorized inventory; never query additional hosts. */
export function filterInventory(ports, query = '', kind = '', admin = '', oper = '', labels = new Map()) {
    const terms = String(query).trim().toLowerCase().split(/\s+/).filter(Boolean);
    return ports.filter(p => {
        if (kind && (kinds.includes(p.kind) ? p.kind : 'unknown') !== kind) return false;
        if (admin && String(portValue(p,'admin_status') == null ? 'missing' : portValue(p,'admin_status')) !== admin) return false;
        if (oper && String(portValue(p,'oper_status') == null ? 'missing' : portValue(p,'oper_status')) !== oper) return false;
        const peers = Array.isArray(p.neighbors) ? p.neighbors.map(n=>labels.get(String(n.hostid)) || String(n.hostid)) : [];
        const haystack = [p.ifindex,portValue(p,'if_name'),portValue(p,'if_descr'),portValue(p,'if_alias'),p.aggregation_ifindex,...(Array.isArray(p.members)?p.members:[]),...peers].filter(v=>v!=null).join(' ').toLowerCase();
        return terms.every(term=>haystack.includes(term));
    });
}

function renderInventoryList(ports, labels, initialTable = false) {
    const root = el('div','margin-top:8px');
    const controls = el('div','display:flex;flex-wrap:wrap;gap:6px;align-items:center');
    const input = el('input','min-width:120px;flex:1;background:var(--nt-surface-2);color:var(--nt-text);border:1px solid var(--nt-line);padding:4px');
    input.type='search'; input.placeholder=t('faceplate.search'); input.setAttribute('aria-label',t('faceplate.search')); input.value='';
    controls.appendChild(input);
    function select(label, options) {
        const s=el('select','max-width:100%;background:var(--nt-surface-2);color:var(--nt-text);border:1px solid var(--nt-line);padding:4px');
        s.setAttribute('aria-label',t(label));
        for (const [value,key] of options) {const o=el('option','',t(key));o.value=value;s.appendChild(o);}
        s.value='';controls.appendChild(s);return s;
    }
    const kind=select('faceplate.kind',[['','faceplate.all_kinds'],...kinds.map((k,i)=>[k,kindKeys[i]])]);
    const admin=select('faceplate.admin',[['','faceplate.all_admin'],['1','faceplate.up'],['2','faceplate.down'],['3','faceplate.testing'],['missing','faceplate.missing']]);
    const oper=select('faceplate.oper',[['','faceplate.all_oper'],...stateKeys.slice(1).map((k,i)=>[String(i+1),k]),['missing','faceplate.missing']]);
    const toggle=el('button','padding:4px;border:1px solid var(--nt-line);background:var(--nt-surface-2);color:var(--nt-text)',t(initialTable?'faceplate.cards':'faceplate.table'));
    toggle.type='button';controls.appendChild(toggle);
    const reset=el('button','padding:4px',t('faceplate.reset'));reset.type='button';controls.appendChild(reset);
    const count=el('div','font-size:11px;color:var(--nt-muted);margin:5px 0');count.setAttribute('aria-live','polite');
    const content=el('div','overflow:auto;max-height:60vh;height:auto');
    root.appendChild(controls);root.appendChild(count);root.appendChild(content);
    let table=initialTable,sortColumn=-1,sortDirection=1;
    const sortKeys=['if_name','kind','if_alias','admin_status','oper_status','speed_bps','in_bps','out_bps','members','neighbors'];
    function sortValue(p,key) {
        if(key==='kind') return p.kind;
        if(key==='members') return Array.isArray(p.members)?p.members.length:p.aggregation_ifindex?1:null;
        if(key==='neighbors') return Array.isArray(p.neighbors)?p.neighbors.length:0;
        return portValue(p,key);
    }
    function draw() {
        const rows=filterInventory(ports,input.value,kind.value,admin.value,oper.value,labels);
        if(sortColumn>=0) rows.sort((a,b)=>{
            const x=sortValue(a,sortKeys[sortColumn]),y=sortValue(b,sortKeys[sortColumn]);
            if(x==null||y==null) return x==null?(y==null?0:1):-1;
            return sortDirection*(typeof x==='number'&&typeof y==='number'?x-y:String(x).localeCompare(String(y),undefined,{numeric:true}));
        });
        count.textContent=String(rows.length)+' / '+String(ports.length);
        content.replaceChildren();
        if (!rows.length) {content.appendChild(el('div','',t('faceplate.no_matches')));return;}
        if (!table) {
            kinds.forEach((k,i)=>{
                const group=rows.filter(p=>(kinds.includes(p.kind)?p.kind:'unknown')===k);
                if (!group.length) return;
                content.appendChild(el('div','font-weight:600;margin-top:6px',t(kindKeys[i])+' ('+group.length+')'));
                const grid=el('div','display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:4px');
                group.forEach(p=>grid.appendChild(portCard(p,labels)));content.appendChild(grid);
            });
            return;
        }
        const grid=el('table','width:100%;border-collapse:collapse;font-size:11px;text-align:left');
        const headings=['faceplate.interface','faceplate.kind','faceplate.alias','faceplate.admin','faceplate.oper','faceplate.speed','faceplate.in','faceplate.out','faceplate.members','faceplate.neighbors'];
        const head=el('thead',''), hr=el('tr','');
        headings.forEach((k,i)=>{const th=el('th','position:sticky;top:0;z-index:1;background:var(--nt-surface);padding:5px;border-bottom:1px solid var(--nt-line)');th.setAttribute('scope','col');th.setAttribute('aria-sort',sortColumn===i?(sortDirection===1?'ascending':'descending'):'none');const b=el('button','padding:2px;white-space:normal',t(k)+(sortColumn===i?(sortDirection===1?' ↑':' ↓'):''));b.type='button';b.addEventListener('click',()=>{sortDirection=sortColumn===i?-sortDirection:1;sortColumn=i;draw();});th.appendChild(b);hr.appendChild(th);});
        head.appendChild(hr);grid.appendChild(head);
        const tbody=el('tbody','');const detail=el('div','margin-top:5px');
        for (const p of rows) {
            const tr=el('tr','border-bottom:1px solid var(--nt-line)');
            const td=el('td','padding:4px;overflow-wrap:anywhere');
            const b=el('button','cursor:pointer;color:var(--nt-text);background:var(--nt-surface-2);border:1px solid var(--nt-line)',String(portValue(p,'if_name')||portValue(p,'if_descr')||'')+' #'+p.ifindex);
            b.type='button';b.addEventListener('click',()=>{const card=portCard(p,labels);card.open=true;detail.replaceChildren(card);});td.appendChild(b);tr.appendChild(td);
            const members=Array.isArray(p.members)&&p.members.length?p.members.join(', '):p.aggregation_ifindex?'#'+p.aggregation_ifindex:null;
            const peers=Array.isArray(p.neighbors)?p.neighbors.map(n=>(labels.get(String(n.hostid))||String(n.hostid))+' ('+t(n.edge_confirmed===true?'faceplate.confirmed':'faceplate.unconfirmed')+')').join(', '):'';
            const vals=[t(kindKeys[kinds.indexOf(p.kind)]||'faceplate.unknown'),valueLabel(portValue(p,'if_alias')),t(stateKeys[portValue(p,'admin_status')]||'faceplate.missing'),t(stateKeys[portValue(p,'oper_status')]||'faceplate.missing'),...['speed_bps','in_bps','out_bps'].map(k=>valueLabel(portValue(p,k),'bps')),valueLabel(members),peers||t('faceplate.no_neighbors')];
            vals.forEach((v,i)=>{const cell=el('td','padding:4px;overflow-wrap:anywhere');if(i===2)cell.appendChild(stateMarker(portValue(p,'admin_status'),portValue(p,'admin_status')===1?1:null,String(v)));else if(i===3)cell.appendChild(stateMarker(portValue(p,'admin_status'),portValue(p,'oper_status'),String(v)));else cell.textContent=String(v);tr.appendChild(cell);});tbody.appendChild(tr);
        }
        grid.appendChild(tbody);content.appendChild(grid);content.appendChild(detail);
    }
    reset.addEventListener('click',()=>{input.value='';kind.value='';admin.value='';oper.value='';sortColumn=-1;sortDirection=1;draw();});
    input.addEventListener('input',draw);[kind,admin,oper].forEach(s=>s.addEventListener('change',draw));
    toggle.addEventListener('click',()=>{table=!table;toggle.textContent=t(table?'faceplate.cards':'faceplate.table');draw();});
    draw();return root;
}

/** Native modal: top layer avoids clipping by the map/detail panel.
 * Keep it inside the module root for theme inheritance and fullscreen support.
 * No global inventory cache: every open uses the current scoped URL.
 */
export function createFaceplate(hostid, dataUrl, labels = new Map()) {
    const url = inventoryUrl(dataUrl, hostid, window.location.href);
    if (!url) return null;
    const root = el('div', 'margin-top:8px');
    const button = el('button', 'cursor:pointer;width:100%;padding:5px;color:var(--nt-text);background:var(--nt-surface-2);border:1px solid var(--nt-line);border-radius:4px', t('faceplate.load'));
    button.type = 'button';
    root.appendChild(button);
    button.addEventListener('click', async () => {
        if (button.disabled) return;
        const dialog = el('dialog','box-sizing:border-box;width:min(1240px,96vw);height:min(820px,90vh);max-width:96vw;max-height:94vh;min-width:0;min-height:0;resize:both;overflow:auto;padding:0;border:1px solid var(--nt-line);border-radius:8px;background:var(--nt-surface);color:var(--nt-text);box-shadow:0 12px 48px #0005');
        dialog.setAttribute('aria-label',t('faceplate.inventory'));
        dialog.style.margin='auto';
        const header=el('div','position:sticky;top:0;z-index:1;display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:12px;background:var(--nt-surface);border-bottom:1px solid var(--nt-line)');
        header.appendChild(el('strong','flex:1;overflow-wrap:anywhere',t('faceplate.inventory')+' — '+(labels.get(String(hostid))||String(hostid))));
        const maximize=el('button','padding:5px',t('faceplate.maximize'));maximize.type='button';
        const close=el('button','padding:5px',t('faceplate.close'));close.type='button';
        header.appendChild(maximize);header.appendChild(close);dialog.appendChild(header);
        const body=el('div','padding:12px;min-width:0');body.setAttribute('aria-live','polite');dialog.appendChild(body);
        let expanded=false, closed=false;
        const mount=document.getElementById('nt-root') || document.body;
        if (!mount || typeof dialog.showModal !== 'function') {
            root.appendChild(el('div','color:var(--nt-muted)',t('faceplate.unavailable')));
            return;
        }
        const cleanup=()=>{
            if (closed) return;
            closed=true;dialog.remove();button.disabled=false;
            if (button.isConnected) button.focus();
        };
        close.addEventListener('click',()=>dialog.close());
        dialog.addEventListener('close',cleanup);
        maximize.addEventListener('click',()=>{
            expanded=!expanded;
            dialog.style.width=expanded?'96vw':'min(1240px,96vw)';
            dialog.style.height=expanded?'94vh':'min(820px,90vh)';
            maximize.textContent=t(expanded?'faceplate.restore':'faceplate.maximize');
        });
        button.disabled=true;
        mount.appendChild(dialog);
        try {
            dialog.showModal();
            close.focus();
            body.replaceChildren(el('div','color:var(--nt-muted)',t('faceplate.loading')));
            const data=await fetchJson(url);
            if (closed || !dialog.isConnected) return;
            if (!root.isConnected) {dialog.close();return;}
            if (!data || data.error || String(data.hostid)!==String(hostid) || !Array.isArray(data.ports)) throw new Error(t('faceplate.unavailable'));
            body.replaceChildren();
            if (data.graph_incomplete || data.truncated) body.appendChild(el('div','font-weight:600',t('faceplate.incomplete')));
            const summary=el('div','display:flex;gap:12px;flex-wrap:wrap;margin-bottom:12px');
            const totals=[[t('faceplate.interface'),data.ports.length],...kinds.map((k,i)=>[t(kindKeys[i]),data.ports.filter(p=>(kinds.includes(p.kind)?p.kind:'unknown')===k).length])];
            totals.forEach(([label,n])=>{
                const tile=el('div','padding:8px 12px;border:1px solid var(--nt-line);border-radius:5px;background:var(--nt-surface-2)');
                tile.appendChild(el('strong','display:block;font-size:18px',String(n)));tile.appendChild(el('span','font-size:11px',label));summary.appendChild(tile);
            });
            body.appendChild(summary);
            // Descriptive recognition does not validate connector geometry.
            const model = data.recognized_model;
            if (!data.truncated && model && model.recognition === 'snmp_sysdescr'
                    && typeof model.vendor === 'string' && model.vendor.length > 0 && model.vendor.length <= 128
                    && typeof model.model === 'string' && model.model.length > 0 && model.model.length <= 128) {
                const identity = el('div','margin:8px 0;padding:8px;border:1px solid var(--nt-line);border-radius:5px;overflow-wrap:anywhere');
                identity.appendChild(el('strong','display:block',model.vendor+' '+model.model));
                identity.appendChild(el('div','font-size:11px;color:var(--nt-muted)',t('faceplate.model_recognized')));
                body.appendChild(identity);
            }
            const physical=!data.truncated?renderPhysical(data.physical_layout,data.ports,labels):null;
            const generic=!physical&&!data.truncated?renderGeneric(data.ports,labels):null;
            const tabs=el('div','display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px');
            const content=el('div','min-width:0');
            body.appendChild(tabs);body.appendChild(content);
            const views=[
                ['faceplate.faceplate',()=>physical||generic||el('div','color:var(--nt-muted)',t('faceplate.no_profile'))],
                ['faceplate.table',()=>renderInventoryList(data.ports,labels,true)],
                ['faceplate.lag',()=>renderInventoryList(data.ports.filter(p=>p.kind==='aggregation'),labels,false)]
            ];
            const buttons=[];
            function activate(index) {
                buttons.forEach((b,i)=>{b.setAttribute('aria-pressed',String(i===index));b.style.fontWeight=i===index?'bold':'normal';});
                content.replaceChildren(views[index][1]());
            }
            views.forEach(([key],i)=>{
                const b=el('button','padding:6px 12px;border:1px solid var(--nt-line);background:var(--nt-surface-2);color:var(--nt-text)',t(key));
                b.type='button';b.addEventListener('click',()=>activate(i));buttons.push(b);tabs.appendChild(b);
            });
            activate(physical||generic?0:1);
        } catch (error) {
            if (!closed && dialog.isConnected) body.replaceChildren(el('div','color:var(--nt-crit-text)',String(error.message||t('faceplate.unavailable'))));
            if (!dialog.open) cleanup();
        }
    });
    return root;
}
