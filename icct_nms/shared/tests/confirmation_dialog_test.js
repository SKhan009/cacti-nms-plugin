const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(require('node:path').join(__dirname,'../js/inventory.js'),'utf8');
let accepted = false, dialogs = 0, submitted = 0;
const context = {icctShowMessage: async options => {
    assert.equal(options.confirm, true);
    dialogs++;
    return accepted;
}};
vm.runInNewContext(source.slice(source.indexOf('const confirmedActions'),source.indexOf("document.querySelectorAll('form[data-confirm-action]")), context);
const form = {isConnected:true,requestSubmit(button) {
    assert.equal(button, trigger);
    const replay = event();
    context.icctConfirmAction(replay, {});
    assert.equal(replay.cancelled, false);
    submitted++;
}};
const trigger = {form,disabled:false,name:'operation',value:'reset'};
const event = () => ({currentTarget:form,submitter:trigger,cancelled:false,preventDefault(){this.cancelled=true;}});
(async () => {
    const cancelled = event();
    await context.icctConfirmAction(cancelled, {});
    assert.equal(cancelled.cancelled,true);
    assert.equal(submitted,0);
    accepted = true;
    await context.icctConfirmAction(event(), {});
    assert.equal(submitted,1);
    assert.equal(dialogs,2);
    trigger.disabled = true;
    await context.icctConfirmAction(event(), {});
    assert.equal(submitted,1);
    console.log('PASS: cancel, single confirmation, original submitter and disabled control.');
})().catch(error=>{console.error(error);process.exitCode=1;});
