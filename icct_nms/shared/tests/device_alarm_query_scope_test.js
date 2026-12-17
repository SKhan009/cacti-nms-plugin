'use strict';
const fs = require('fs'), assert = require('assert'), vm = require('vm');
const source = fs.readFileSync(require('path').join(__dirname,'../../fcaps/js/fcaps.js'),'utf8');
const classify = source.match(/function isQueryGraph\(item\) \{[\s\S]*?\n    \}/)[0];
const associated = source.match(/function associated\(\) \{[\s\S]*?\n    \}/)[0];
const context = {queryGraphIds:[22,23],templateLinks:null,basicGraphIds:null,
    catalogue:[{template_id:1},{template_id:22}], document:{querySelectorAll:()=>[
        {dataset:{graphTemplateId:'1'}},{dataset:{graphTemplateId:'21'}},{dataset:{graphTemplateId:'23'}}
    ]}};
vm.createContext(context);
vm.runInContext(classify+'\n'+associated,context);
assert.equal(context.isQueryGraph({template_id:22}),true);
assert.equal(context.isQueryGraph({template_id:1}),false);
assert.deepEqual(Array.from(context.associated()),[1,22]);
context.templateLinks={queryGraphs:{'50':[21,22]}};
context.selectedAlarmTemplate=()=> '50';
assert.equal(context.isQueryGraph({template_id:21}),true);
assert.equal(context.isQueryGraph({template_id:1}),false);
console.log('Device alarm query classification and visibility tests passed.');
