import assert from 'node:assert/strict';

globalThis.window = { NT_CONFIG: {lang: 'en'}, location: {href: 'https://example.test/zabbix/zabbix.php'} };
const { inventoryUrl, portValue, createFaceplate } = await import('../assets/js/modules/faceplate.js');

const origin = window.location.href;
const group = new URL(inventoryUrl('zabbix.php?action=network.topology.data&groupids%5B%5D=12&groupids%5B%5D=34&ping_only=1', '99', origin));
assert.deepEqual(group.searchParams.getAll('groupids[]'), ['12','34']);
assert.equal(group.searchParams.get('ping_only'), '1');
assert.equal(group.searchParams.get('port_inventory_hostid'), '99');
const hops = new URL(inventoryUrl('zabbix.php?action=network.topology.data&hostid=8&hops=3&ping_only=0', '99', origin));
assert.equal(hops.searchParams.get('hostid'), '8');
assert.equal(hops.searchParams.get('hops'), '3');
assert.equal(hops.searchParams.get('ping_only'), '0');
assert.equal(inventoryUrl('https://other.test/zabbix.php?action=network.topology.data','99',origin), null);
assert.equal(inventoryUrl('zabbix.php?action=other','99',origin), null);
assert.equal(inventoryUrl('zabbix.php?action=network.topology.data','ghost-1',origin), null);
assert.equal(portValue({fields:{in_bps:{value:0}}},'in_bps'),0);
assert.equal(portValue({fields:{in_bps:{value:''}}},'in_bps'),null);
assert.equal(portValue({fields:{}},'in_bps'),null);
assert.equal(portValue({},'in_bps'),null);

class Element {
    constructor(tag) { this.tag = tag; this.style = {}; this.children = []; this.textContent = ''; this.isConnected = true; this.events = {}; }
    appendChild(child) { this.children.push(child); return child; }
    replaceChildren(...children) { this.children = children; }
    setAttribute() {}
    addEventListener(name, fn) { this.events[name] = fn; }
    get innerHTML() { throw new Error('Unsafe HTML access'); }
    set innerHTML(_) { throw new Error('Unsafe HTML write'); }
}
globalThis.document = {createElement: tag => new Element(tag)};
const flatten = node => [node.textContent, ...node.children.map(flatten)].join(' ');
let requests = 0;
const fixture = {hostid:'99',graph_incomplete:true,ports:[
    {ifindex:'17',kind:'ethernet_candidate',fields:{if_name:{value:'<script>synthetic</script>'},oper_status:{value:1},admin_status:{value:2},in_bps:{value:0}},neighbors:[
        {hostid:'42',sources:['fdb'],edge_confirmed:false,confidence:0,port_mapping:'unique_ifname',shared_port:true}]},
    {ifindex:'200',kind:'aggregation',fields:{}},
    {ifindex:'300',kind:'vlan',fields:{}},
    {ifindex:'400',kind:'logical',fields:{}},
    {ifindex:'500',kind:'unknown',fields:{}}
]};
globalThis.fetch = async (url, opts) => {
    requests++;
    assert.equal(new URL(url).searchParams.get('port_inventory_hostid'),'99');
    assert.equal(opts.credentials,'same-origin');
    return {ok:true,text:async()=>JSON.stringify(fixture)};
};
const root = createFaceplate('99',group.href,new Map([['42','Synthetic peer']]));
assert.equal(requests,0,'No inventory query until clicked');
await root.children[0].events.click();
assert.equal(requests,1);
const rendered = flatten(root);
for (const label of ['Ethernet candidates','Link aggregation','VLAN interfaces','Logical interfaces','Unknown','0 bps','Not available','Synthetic peer','Not confirmed','<script>synthetic</script>','Shared port observation','incomplete']) {
    assert.ok(rendered.includes(label),label);
}
assert.ok(!rendered.includes('Confirmed edge'));
assert.equal(root.children[0].disabled,false);
fixture.hostid = '100';
await root.children[0].events.click();
assert.ok(flatten(root).includes('Port inventory unavailable'));
assert.ok(!flatten(root).includes('Synthetic peer'));
console.log('FaceplateTest PASS');
