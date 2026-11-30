import assert from 'node:assert/strict';

globalThis.window = { NT_CONFIG: {lang: 'en'}, location: {href: 'https://example.test/zabbix/zabbix.php'} };
const { inventoryUrl, portValue, createFaceplate, physicalSlots, connectorGraphic, filterInventory } = await import('../assets/js/modules/faceplate.js');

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
    constructor(tag) { this.tag = tag; this.style = {}; this.children = []; this.textContent = ''; this.isConnected = true; this.events = {}; this.attributes = {}; }
    appendChild(child) { this.children.push(child); return child; }
    replaceChildren(...children) { this.children = children; }
    setAttribute(key, value) { this.attributes[key] = value; }
    addEventListener(name, fn) { this.events[name] = fn; }
    get innerHTML() { throw new Error('Unsafe HTML access'); }
    set innerHTML(_) { throw new Error('Unsafe HTML write'); }
}
globalThis.document = {createElement: tag => new Element(tag), createElementNS: (ns, tag) => { assert.equal(ns, 'http://www.w3.org/2000/svg'); return new Element(tag); }};
assert.equal(connectorGraphic('invalid'), null);
for (const kind of ['rj45','sfp','sfp+','combo']) {
    const svg = connectorGraphic(kind);
    assert.equal(svg.tag,'svg');
    assert.equal(svg.attributes['aria-hidden'],'true');
    assert.equal(svg.children.length,kind === 'combo' ? 2 : 1);
    assert.equal(svg.children[0].tag,'g');
}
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
const layout = {validated:true,identity:{vendor:'Synthetic',model:'Fixture',revision:'A'},source:'Synthetic source',slots:[
    {id:'1',connector:'rj45',row:0,column:0,ifindex:'17'},
    {id:'S1',connector:'sfp+',row:0,column:1,ifindex:null}
]};
assert.equal(physicalSlots(layout,fixture.ports)[0].port,fixture.ports[0]);
assert.equal(physicalSlots(layout,fixture.ports)[1].port,null);
for (const patch of [{ifindex:'999'},{ifindex:'200'},{row:-1},{column:96},{connector:'unknown'},{id:'1'},{row:0,column:0},{ifindex:'17'}]) {
    const invalid = {...layout,slots:[layout.slots[0],{...layout.slots[1],...patch}]};
    assert.equal(physicalSlots(invalid,fixture.ports),null);
}
fixture.physical_layout = {...layout,recognition:'host_tag'};
await root.children[0].events.click();
assert.ok(flatten(root).includes('Verified physical faceplate'));
assert.ok(flatten(root).includes('Profile selected by administrator host tag'));
assert.ok(flatten(root).includes('Administratively disabled'));
assert.ok(flatten(root).includes('Not monitored'));
const find = (node,predicate) => predicate(node) ? node : node.children.map(c=>find(c,predicate)).find(Boolean);
const slot = find(root,n=>n.tag==='button' && n.textContent==='1 · RJ45');
assert.ok(slot && slot.events.click);
slot.events.click();
const opened = find(root,n=>n.tag==='details' && n.open===true);
assert.ok(opened && flatten(opened).includes('Synthetic peer'));
const combo = {...layout,slots:[{...layout.slots[0],connector:'combo'}]};
assert.equal(physicalSlots(combo,fixture.ports).length,1);
assert.equal(physicalSlots(combo,fixture.ports)[0].port,fixture.ports[0]);
fixture.physical_layout = combo;
await root.children[0].events.click();
const comboButton = find(root,n=>n.tag==='button' && n.textContent==='1 · RJ45 / SFP');
assert.ok(comboButton);
assert.equal(comboButton.children.filter(n=>n.tag==='svg').length,1);
assert.equal(comboButton.children.find(n=>n.tag==='svg').children.length,2);
assert.ok(flatten(comboButton).includes('Shared port; active medium unknown'));
comboButton.events.click();
assert.ok(flatten(find(root,n=>n.tag==='details' && n.open===true)).includes('Synthetic peer'));
fixture.physical_layout = {...layout,recognition:'snmp'};
await root.children[0].events.click();
assert.ok(flatten(root).includes('Profile identified by SNMP'));
for (const validated of [false,undefined,'true']) {
    fixture.physical_layout = {...layout,validated,recognition:'host_tag'};
    await root.children[0].events.click();
    assert.ok(flatten(root).includes('Provisional physical faceplate'));
    assert.ok(!flatten(root).includes('Verified physical faceplate'));
}
fixture.physical_layout = {...layout,recognition:'unknown'};
await root.children[0].events.click();
assert.ok(flatten(root).includes('Recognition method unavailable'));
fixture.physical_layout = {...layout,slots:[{...layout.slots[0],ifindex:'999'}]};
await root.children[0].events.click();
assert.ok(!flatten(root).includes('Verified physical faceplate'));
assert.ok(flatten(root).includes('Ethernet candidates'));
// Local search and filters must preserve zero values and unknown states.
assert.deepEqual(filterInventory(fixture.ports,'synthetic peer','','','',new Map([['42','Synthetic peer']])).map(p=>p.ifindex),['17']);
assert.deepEqual(filterInventory(fixture.ports,'','aggregation').map(p=>p.ifindex),['200']);
assert.deepEqual(filterInventory(fixture.ports,'','','2','1').map(p=>p.ifindex),['17']);
assert.equal(filterInventory(fixture.ports,'','','missing','missing').length,4);
fixture.ports[1].members=['17'];
fixture.ports[0].aggregation_ifindex='200';
fixture.ports[0].membership_evidence={key:'nt.if.stack'};
await root.children[0].events.click();
const search=find(root,n=>n.tag==='input'&&n.type==='search');
assert.ok(search);
search.value='200';search.events.input();
assert.ok(flatten(root).includes('2 / 5'));
const toggle=find(root,n=>n.tag==='button'&&n.textContent==='Table view');
assert.ok(toggle);toggle.events.click();
assert.ok(find(root,n=>n.tag==='table'));
assert.ok(flatten(root).includes('0 bps'));
assert.ok(flatten(root).includes('LAG members / ifIndex'));
search.value='no such interface';search.events.input();
assert.ok(flatten(root).includes('No matching interfaces'));
assert.ok(flatten(root).includes('0 / 5'));
search.value='';search.events.input();
assert.ok(flatten(root).includes('5 / 5'));
fixture.hostid = '100';
await root.children[0].events.click();
assert.ok(flatten(root).includes('Port inventory unavailable'));
assert.ok(!flatten(root).includes('Synthetic peer'));
console.log('FaceplateTest PASS');
