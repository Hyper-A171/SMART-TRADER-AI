import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

// Run the actual Blade function bodies with a local DOM and no network.
const source = readFileSync(new URL('../resources/views/dashboard.blade.php', import.meta.url), 'utf8').replaceAll('\r','');
const functions = [...source.matchAll(/^        (?:async )?function \w+\(.*?\n        \}/gms)].map(m => m[0]);
function fixture() {
    const node = () => ({style:{}, dataset:{}, children:[], append(el){this.children.push(el)},
        appendChild(el){this.append(el)}, replaceChildren(){this.children=[]},
        getContext(){return {}}, insertRow(){const row=node();this.append(row);return row},
        insertCell(){return this.insertRow()},classList:{toggle(){}}});
    const elements = {};
    const doc = {createElement:node, getElementById:id=>elements[id]??=node(), querySelectorAll:()=>[]};
    const opt = {value:'7',dataset:{price:90,symbol:'ITC'},getAttribute(k){return k==='data-symbol'?'ITC':this.dataset.price}};
    const c = {document:doc, instrumentEl:{selectedIndex:0,options:[opt]},maxRiskAllowed:10,
        sideEl:{value:'BUY'}, orderTypeEl:{value:'MARKET'}, qtyEl:{value:'2'}, chartTfEl:{value:'15m'},
        chartInstEl:{options:[opt],selectedIndex:0,value:7}, currentPayload:null,lwcChart:null,mainChart:null,
        oscChart:null,chartRequest:0,updating:false,Chart:class {constructor(ctx,data){this.data=data.data}},
        fetch:async()=>{throw Error('offline')},setTimeout,clearTimeout,AbortController};
    for(const id of 'slEl limitEl targetEl limitGroup riskGroup submitBtn orderValEl riskValEl maxQtyEl sourceBadgeEl lwcContainer tvExternalBox oscSelectEl'.split(' '))c[id]=node();
    vm.runInNewContext(functions.join('\n').replace(/\{\{.*?\}\}/g,'3'), c);
    return c;
}

test('chart inputs are ordered and indicators follow the matching candle',()=>{
    const c=fixture(), bars=[{x:2000},{x:1000},{x:2000}];
    const ordered=c.normalizeCandlesForLwc(bars,{}).ordered;
    assert.equal(ordered.length,2);
    assert.equal(c.mapLwcSeriesFromOrdered(ordered,[10,2,30])[1].value,30);
    assert.equal(c.mapLwcSeries(bars,[1,2,3])[0].time,1);
    assert.equal(c.mapSeries(bars,[1])[1].y,null);
    assert.equal(c.formatNum(null),'—');
    c.renderCharts({candles:[]});
    assert.match(c.sourceBadgeEl.textContent,/NO REAL/);
    c.currentPayload={candles:[{x:1,volume:12}],indicators:{}};
    c.renderOscillatorChart();
    assert.equal(c.oscChart.data.datasets[0].data[0].y,12);
    c.renderExternalTradingViewWidget();
    c.tvExternalBox.children[0].children.at(-1).onerror();
    assert.match(c.tvExternalBox.innerHTML,/local backend/);
});

test('unavailable quotes disable entry and do not silently replace user levels',async()=>{
    const c=fixture();
    c.suggestDefaultLevels(true);
    const stop=c.slEl.value;
    c.renderQuotes({7:{price:91}},[]);
    assert.equal(c.getSelectedMarketPrice(),91);
    assert.equal(c.submitBtn.disabled,false);
    c.renderQuotes({7:{price:null,reason:'DELAYED'}},[]);
    assert.equal(c.submitBtn.disabled,true);
    assert.equal(c.slEl.value,stop);
    c.renderFeedHealth([{symbol:'ITC',provider:'upstox',age:31,status:'DELAYED'}]);
    const body=c.document.getElementById('feedHealthRows');
    assert.equal(body.children[0].children[3].textContent,'DELAYED');
    await c.refreshAgentTelemetry();
    assert.equal(c.updating,false);
    assert.match(body.children[0].children[0].textContent,/unavailable/);
    await c.loadChartData();
    assert.equal(c.document.getElementById('p3IntelligencePanel').hidden,true);
});
