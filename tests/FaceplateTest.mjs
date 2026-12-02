import assert from 'node:assert/strict';

globalThis.window = { NT_CONFIG: {lang: 'en'}, location: {href: 'https://example.test/zabbix/zabbix.php'} };
const { inventoryUrl, portValue, createFaceplate, physicalSlots, connectorGraphic, filterInventory, portState, genericPorts, renderGeneric } = await import('../assets/js/modules/faceplate.js');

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

assert.equal(portState(1,1),'up');
assert.equal(portState(1,2),'down');
assert.equal(portState(2,1),'disabled');
assert.equal(portState(1,null),'unknown');
class Element {
    constructor(tag) { this.tag = tag; this.style = {}; this.children = []; this.textContent = ''; this.isConnected = true; this.events = {}; this.attributes = {}; }
    appendChild(child) { this.children.push(child); return child; }
    replaceChildren(...children) { this.children = children; }
    setAttribute(key, value) { this.attributes[key] = value; }
    addEventListener(name, fn) { this.events[name] = fn; }
    showModal() { this.open = true; }
    close() { this.open = false; if (this.events.close) this.events.close(); }
    focus() { this.focused = true; }
    remove() { this.isConnected = false; const parent=document.body; parent.children=parent.children.filter(c=>c!==this); }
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
document.body = new Element('body');
document.getElementById = () => null;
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
const trigger=root.children[0];
assert.equal(requests,0);
const find=(node,predicate)=>predicate(node)?node:node.children.map(c=>find(c,predicate)).find(Boolean);
const getDialog=()=>document.body.children[0];
const clickLabel=(label)=>{const b=find(getDialog(),n=>n.tag==='button'&&n.textContent===label);assert.ok(b,label);b.events.click();};
async function reopen() {
    if(getDialog()) getDialog().close();
    await trigger.events.click();
    assert.equal(document.body.children.length,1);
    assert.equal(getDialog().open,true);
}
await reopen();
assert.equal(requests,1);
assert.equal(root.children.length,1,'Sidebar holds only launcher');
assert.equal(trigger.disabled,true);
assert.ok(flatten(getDialog()).includes('Generic faceplate'),'Unknown profile defaults to generic');
assert.ok(flatten(getDialog()).includes('physical connector types and positions are not verified'));
assert.equal(find(getDialog(),n=>n.tag==='svg'),undefined);
assert.ok(flatten(getDialog()).includes('Membership not determined'));
const genericTile=find(getDialog(),n=>n.tag==='button'&&n.children.some(c=>c.textContent==='<script>synthetic</script>'));
assert.ok(genericTile);
assert.ok(genericTile.style.cssText.includes('height:auto'));
assert.ok(genericTile.style.cssText.includes('max-height:none'));
assert.ok(genericTile.style.cssText.includes('overflow:visible'));
assert.ok(genericTile.children.some(c=>c.textContent==='#17'));
genericTile.events.click();
assert.ok(flatten(find(getDialog(),n=>n.tag==='details'&&n.open===true)).includes('Synthetic peer'));
assert.ok(flatten(getDialog()).includes('Synthetic peer'));
assert.ok(flatten(getDialog()).includes('<script>synthetic</script>'));
assert.ok(flatten(getDialog()).includes('0 bps'));
assert.ok(flatten(getDialog()).includes('incomplete'));
clickLabel('Maximize');
assert.equal(getDialog().style.width,'96vw');
clickLabel('Restore');
assert.equal(getDialog().style.width,'min(1240px,96vw)');
clickLabel('Faceplate');
assert.ok(flatten(getDialog()).includes('Generic faceplate'));
clickLabel('Link aggregation (LAG)');
assert.ok(flatten(getDialog()).includes('#200'));
assert.ok(!flatten(getDialog()).includes('Synthetic peer'));
assert.ok(flatten(getDialog()).includes('Membership not determined'));
clickLabel('Table view');
const search=find(getDialog(),n=>n.tag==='input'&&n.type==='search');
assert.ok(search);
search.value='synthetic peer';search.events.input();
assert.ok(flatten(getDialog()).includes('1 / 5'));
search.value='no such interface';search.events.input();
assert.ok(flatten(getDialog()).includes('0 / 5'));
clickLabel('Reset filters');
assert.ok(flatten(getDialog()).includes('5 / 5'));
const sortable=find(getDialog(),n=>n.tag==='th');
assert.equal(sortable.attributes['aria-sort'],'none');
sortable.children[0].events.click();
assert.equal(find(getDialog(),n=>n.tag==='th').attributes['aria-sort'],'ascending');
clickLabel('Close');
assert.equal(document.body.children.length,0);
assert.equal(trigger.disabled,false);
assert.equal(trigger.focused,true);
const layout={validated:true,identity:{vendor:'Synthetic',model:'Fixture',revision:'A'},source:'Synthetic source',slots:[
    {id:'1',connector:'rj45',row:0,column:0,ifindex:'17'},
    {id:'S1',connector:'sfp+',row:0,column:1,ifindex:null}
]};
assert.equal(physicalSlots(layout,fixture.ports)[0].port,fixture.ports[0]);
assert.equal(physicalSlots(layout,fixture.ports)[1].port,null);
assert.equal(physicalSlots({...layout,slots:[{...layout.slots[0],nominal_mbps:1000}]},fixture.ports)[0].nominal_mbps,1000);
assert.equal(physicalSlots({...layout,slots:[{...layout.slots[0],nominal_mbps:'1000'}]},fixture.ports),null);
for(const patch of [{ifindex:'999'},{ifindex:'200'},{row:-1},{column:96},{connector:'unknown'},{id:'1'},{row:0,column:0},{ifindex:'17'}]) {
    assert.equal(physicalSlots({...layout,slots:[layout.slots[0],{...layout.slots[1],...patch}]},fixture.ports),null);
}
const syntheticPorts = ['10','2','1'].map(id=>({ifindex:id,kind:'ethernet_candidate',fields:{if_name:{value:'port'+id}}}));
assert.deepEqual(genericPorts([...syntheticPorts,...fixture.ports.slice(1)]).map(p=>p.ifindex),['1','2','10']);
assert.deepEqual(syntheticPorts.map(p=>p.ifindex),['10','2','1']);
assert.equal(renderGeneric(fixture.ports.filter(p=>['vlan','logical','unknown'].includes(p.kind)),new Map()),null);
assert.equal(renderGeneric([],new Map()),null);
fixture.recognized_model={vendor:'Synthetic',model:'<script>model</script>',recognition:'snmp_sysdescr',geometry_verified:false,port_mapping_verified:false};
await reopen();
assert.ok(flatten(getDialog()).includes('Synthetic <script>model</script>'));
assert.ok(flatten(getDialog()).includes('Model identified by SNMP'));
assert.ok(flatten(getDialog()).includes('Generic faceplate'));
assert.equal(find(getDialog(),n=>n.tag==='script'),undefined);
clickLabel('Table view');
assert.ok(flatten(getDialog()).includes('Model identified by SNMP'));
fixture.truncated=true;
await reopen();
assert.ok(find(getDialog(),n=>n.tag==='table'));
assert.ok(!flatten(getDialog()).includes('Generic faceplate'));
assert.ok(!flatten(getDialog()).includes('Model identified by SNMP'));
delete fixture.truncated;
delete fixture.recognized_model;
fixture.physical_layout={...layout,recognition:'host_tag'};
await reopen();
assert.ok(flatten(getDialog()).includes('Verified physical faceplate'));
assert.ok(!flatten(getDialog()).includes('Generic faceplate'));
assert.ok(flatten(getDialog()).includes('Profile selected by administrator host tag'));
assert.ok(flatten(getDialog()).includes('Administratively disabled'));
assert.ok(flatten(getDialog()).includes('Not monitored'));
const selected=find(getDialog(),n=>n.tag==='button'&&n.textContent==='1 · RJ45');
assert.equal(selected.attributes['aria-pressed'],'false');
clickLabel('1 · RJ45');
assert.equal(selected.attributes['aria-pressed'],'true');
assert.ok(flatten(find(getDialog(),n=>n.tag==='details'&&n.open===true)).includes('Synthetic peer'));
fixture.physical_layout={...layout,slots:[{...layout.slots[0],nominal_mbps:10000}]};
await reopen();
const compactTile=find(getDialog(),n=>n.tag==='button'&&n.textContent==='1 · RJ45');
assert.ok(compactTile);
assert.ok(compactTile.children.some(n=>n.textContent==='10 Gbit/s'&&n.attributes['aria-label']==='Nominal capacity: 10 Gbit/s'));
assert.ok(!flatten(compactTile).includes('Nominal capacity:'));
assert.ok(compactTile.style.cssText.includes('min-width:0'));
assert.ok(find(getDialog(),n=>n.style.cssText?.includes('grid-auto-columns:minmax(0,1fr)')));
assert.equal(compactTile.style.gridRow,'1');
assert.equal(compactTile.style.gridColumn,'1');
clickLabel('1 · RJ45');
assert.ok(flatten(getDialog()).includes('Nominal capacity: 10 Gbit/s'));
fixture.ports[0].membership_evidence={key:'nt.lag.attached'};
await reopen();
clickLabel('1 · RJ45');
assert.ok(flatten(getDialog()).includes('LAG attachment evidence'));
delete fixture.ports[0].membership_evidence;
fixture.physical_layout={...layout,slots:[{...layout.slots[0],connector:'combo'}]};
await reopen();
const combo=find(getDialog(),n=>n.tag==='button'&&n.textContent==='1 · RJ45 / SFP');
assert.ok(combo);
assert.equal(combo.children.find(n=>n.tag==='svg').children.length,2);
assert.ok(flatten(combo).includes('Shared port; active medium unknown'));
fixture.physical_layout={...layout,validated:false,recognition:'snmp_sysdescr'};
await reopen();
assert.ok(flatten(getDialog()).includes('Profile identified by SNMP'));
assert.ok(flatten(getDialog()).includes('Provisional physical faceplate'));
assert.ok(!flatten(getDialog()).includes('Verified physical faceplate'));
for(const validated of [false,undefined,'true']) {
    fixture.physical_layout={...layout,validated,recognition:'snmp'};
    await reopen();
    assert.ok(flatten(getDialog()).includes('Provisional physical faceplate'));
    assert.ok(!flatten(getDialog()).includes('Verified physical faceplate'));
}
assert.deepEqual(filterInventory(fixture.ports,'','aggregation').map(p=>p.ifindex),['200']);
assert.deepEqual(filterInventory(fixture.ports,'','','2','1').map(p=>p.ifindex),['17']);
assert.equal(filterInventory(fixture.ports,'','','missing','missing').length,4);
fixture.hostid='100';
await reopen();
assert.ok(flatten(getDialog()).includes('Port inventory unavailable'));
assert.ok(!flatten(getDialog()).includes('Synthetic peer'));
getDialog().close();
console.log('FaceplateTest PASS');

// Wireless-only inventories must render without implying physical connectors.
const wirelessFixture = [
    {ifindex:'801',kind:'wireless',fields:{if_descr:{value:'fixture-wlan-a'},admin_status:{value:1},oper_status:{value:1}}},
    {ifindex:'802',kind:'wireless',fields:{if_descr:{value:'fixture-wlan-b'},admin_status:{value:2},oper_status:{value:2}}}
];
assert.deepEqual(genericPorts(wirelessFixture),[]);
assert.deepEqual(filterInventory(wirelessFixture,'','wireless').map(p=>p.ifindex),['801','802']);
const wirelessView=renderGeneric(wirelessFixture,new Map());
assert.ok(flatten(wirelessView).includes('Wireless interfaces (2)'));
assert.ok(flatten(wirelessView).includes('Administratively disabled (1)'));
assert.ok(flatten(wirelessView).includes('Up (1)'));
assert.ok(!flatten(wirelessView).includes('Membership not determined'));
assert.equal(find(wirelessView,n=>n.tag==='svg'),undefined);
const wirelessTile=find(wirelessView,n=>n.tag==='button'&&n.children.some(c=>c.textContent==='fixture-wlan-a'));
assert.ok(wirelessTile);
wirelessTile.events.click();
assert.ok(find(wirelessView,n=>n.tag==='details'&&n.open===true));
