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
            if (!data.ports.length) body.appendChild(el('div', '', t('faceplate.empty')));
            kinds.forEach((kind,i) => {
                const ports = data.ports.filter(p => (kinds.includes(p.kind) ? p.kind : 'unknown') === kind);
                if (!ports.length) return;
                body.appendChild(el('div', 'font-weight:600;margin-top:6px', t(kindKeys[i]) + ' (' + ports.length + ')'));
                const grid = el('div', 'display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:4px');
                ports.forEach(p => grid.appendChild(portCard(p, labels)));
                body.appendChild(grid);
            });
        } catch (error) {
            if (root.isConnected) body.replaceChildren(el('div', 'color:var(--nt-crit-text)', String(error.message || t('faceplate.unavailable'))));
        } finally {
            button.disabled = false;
            button.textContent = t('faceplate.reload');
        }
    });
    return root;
}
