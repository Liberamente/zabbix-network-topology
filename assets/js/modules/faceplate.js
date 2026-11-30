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

const kinds = ['ethernet_candidate', 'aggregation', 'vlan', 'logical', 'unknown'];
const kindKeys = ['faceplate.ethernet', 'faceplate.lag', 'faceplate.vlan',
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
    if (port.aggregation_ifindex) line(card,t('faceplate.parent_lag'),'#' + String(port.aggregation_ifindex));
    if (port.membership_evidence && port.membership_evidence.key) line(card,t('faceplate.evidence'),String(port.membership_evidence.key));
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
        slots.push({id:s.id,connector:s.connector,row:s.row,column:s.column,port});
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
        layout.recognition === 'snmp' ? t('faceplate.recognition_snmp') : t('faceplate.recognition_unknown');
    root.appendChild(el('div','font-size:11px;color:var(--nt-muted)',recognition));
    const identity = layout.identity || {};
    root.appendChild(el('div','font-size:11px;overflow-wrap:anywhere', [identity.vendor,identity.model,identity.revision].filter(v => typeof v === 'string').join(' ')));
    if (typeof layout.source === 'string') root.appendChild(el('div','font-size:10px;color:var(--nt-muted);overflow-wrap:anywhere',layout.source));
    const scroll = el('div','overflow-x:auto;padding:5px');
    const grid = el('div','display:grid;grid-auto-columns: minmax(48px, max-content);grid-auto-rows:auto;gap:4px;width:max-content');
    const detail = el('div','margin-top:5px');
    detail.setAttribute('aria-live','polite');
    slots.forEach(s => {
        const p = s.port;
        const admin = p ? portValue(p,'admin_status') : null;
        const oper = p ? portValue(p,'oper_status') : null;
        const state = !p ? t('faceplate.unmonitored') : admin === 2 ? t('faceplate.admin_disabled') : t(stateKeys[oper] || 'faceplate.missing');
        const b = el('button','min-width:48px;min-height:44px;padding:4px;border:1px solid var(--nt-line);border-radius:3px;background:var(--nt-surface-2);color:var(--nt-text);font-size:10px;overflow-wrap:anywhere',s.id + ' · ' + (s.connector === 'combo' ? 'RJ45 / SFP' : s.connector.toUpperCase()));
        b.type = 'button';
        b.style.gridRow = String(s.row+1);
        b.style.gridColumn = String(s.column+1);
        b.style.borderStyle = p ? 'solid' : 'dashed';
        const graphic = connectorGraphic(s.connector);
        if (graphic) {
            graphic.style.display = 'block';
            graphic.style.margin = '3px auto';
            b.appendChild(graphic);
        }
        const marker = el('div','font-weight:600',state);
        if (p && admin !== 2 && oper === 1) marker.style.color = 'var(--nt-ok-text, var(--nt-text))';
        if (p && admin === 1 && oper === 2) marker.style.color = 'var(--nt-crit-text, var(--nt-text))';
        b.appendChild(marker);
        if (s.connector === 'combo') {
            b.appendChild(el('div','font-size:10px;color:var(--nt-muted)',t('faceplate.combo_shared')));
        }
        b.disabled = !p;
        if (p) b.addEventListener('click',() => {
            const card = portCard(p,labels);
            card.open = true;
            detail.replaceChildren(card);
        });
        grid.appendChild(b);
    });
    scroll.appendChild(grid);
    root.appendChild(scroll);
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

function renderInventoryList(ports, labels) {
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
    const toggle=el('button','padding:4px;border:1px solid var(--nt-line);background:var(--nt-surface-2);color:var(--nt-text)',t('faceplate.table'));
    toggle.type='button';controls.appendChild(toggle);
    const count=el('div','font-size:11px;color:var(--nt-muted);margin:5px 0');count.setAttribute('aria-live','polite');
    const content=el('div','overflow-x:auto');
    root.appendChild(controls);root.appendChild(count);root.appendChild(content);
    let table=false;
    function draw() {
        const rows=filterInventory(ports,input.value,kind.value,admin.value,oper.value,labels);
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
        headings.forEach(k=>{const th=el('th','padding:5px;border-bottom:1px solid var(--nt-line)',t(k));th.setAttribute('scope','col');hr.appendChild(th);});
        head.appendChild(hr);grid.appendChild(head);
        const tbody=el('tbody','');const detail=el('div','margin-top:5px');
        for (const p of rows) {
            const tr=el('tr','border-bottom:1px solid var(--nt-line)');
            const td=el('td','padding:4px;overflow-wrap:anywhere');
            const b=el('button','cursor:pointer;color:var(--nt-text);background:var(--nt-surface-2);border:1px solid var(--nt-line)',String(portValue(p,'if_name')||portValue(p,'if_descr')||'')+' #'+p.ifindex);
            b.type='button';b.addEventListener('click',()=>{const card=portCard(p,labels);card.open=true;detail.replaceChildren(card);});td.appendChild(b);tr.appendChild(td);
            const members=Array.isArray(p.members)&&p.members.length?p.members.join(', '):p.aggregation_ifindex?'#'+p.aggregation_ifindex:null;
            const peers=Array.isArray(p.neighbors)?p.neighbors.map(n=>labels.get(String(n.hostid))||String(n.hostid)).join(', '):'';
            const vals=[t(kindKeys[kinds.indexOf(p.kind)]||'faceplate.unknown'),valueLabel(portValue(p,'if_alias')),t(stateKeys[portValue(p,'admin_status')]||'faceplate.missing'),t(stateKeys[portValue(p,'oper_status')]||'faceplate.missing'),...['speed_bps','in_bps','out_bps'].map(k=>valueLabel(portValue(p,k),'bps')),valueLabel(members),peers||t('faceplate.no_neighbors')];
            vals.forEach(v=>tr.appendChild(el('td','padding:4px;overflow-wrap:anywhere',String(v))));tbody.appendChild(tr);
        }
        grid.appendChild(tbody);content.appendChild(grid);content.appendChild(detail);
    }
    input.addEventListener('input',draw);[kind,admin,oper].forEach(s=>s.addEventListener('change',draw));
    toggle.addEventListener('click',()=>{table=!table;toggle.textContent=t(table?'faceplate.cards':'faceplate.table');draw();});
    draw();return root;
}

export function createFaceplate(hostid, dataUrl, labels = new Map()) {
    const url = inventoryUrl(dataUrl, hostid, window.location.href);
    if (!url) return null;
    const root = el('div', 'margin-top:8px');
    const button = el('button', 'cursor:pointer;width:100%;padding:5px;color:var(--nt-text);background:var(--nt-surface-2);border:1px solid var(--nt-line);border-radius:4px', t('faceplate.load'));
    button.type = 'button';
    const body = el('div', 'margin-top:5px');
    body.setAttribute('aria-live', 'polite');
    root.appendChild(button);
    root.appendChild(body);
    button.addEventListener('click', async () => {
        button.disabled = true;
        body.replaceChildren(el('div', 'color:var(--nt-muted)', t('faceplate.loading')));
        try {
            const data = await fetchJson(url);
            if (!root.isConnected) return;
            if (!data || data.error || String(data.hostid) !== String(hostid) || !Array.isArray(data.ports)) {
                throw new Error(t('faceplate.unavailable'));
            }
            body.replaceChildren(el('div', 'color:var(--nt-muted);font-size:11px;margin-bottom:5px', t('faceplate.generic_hint')));
            if (data.graph_incomplete || data.truncated) body.appendChild(el('div', 'font-weight:600', t('faceplate.incomplete')));
            const physical = !data.truncated ? renderPhysical(data.physical_layout, data.ports, labels) : null;
            if (physical) body.appendChild(physical);
            if (!data.ports.length) body.appendChild(el('div', '', t('faceplate.empty')));
            body.appendChild(renderInventoryList(data.ports, labels));
        } catch (error) {
            if (root.isConnected) body.replaceChildren(el('div', 'color:var(--nt-crit-text)', String(error.message || t('faceplate.unavailable'))));
        } finally {
            button.disabled = false;
            button.textContent = t('faceplate.reload');
        }
    });
    return root;
}
