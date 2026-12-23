const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const src = fs.readFileSync(__dirname + '/../js/inventory.js', 'utf8');
function element() {
    const listeners = {};
    return {dataset:{}, children:[], append(x){ this.children.push(x); },
        addEventListener(name,fn){ listeners[name]=fn; },
        emit(name){ listeners[name]({preventDefault(){}}); },
        setAttribute(name,v){ this[name]=v; }};
}
const document=element(), window=element(), panel=element(), form=element();
form.elements={auth_method:element()};
document.createElement=element;
let wrap;
const input=Object.assign(element(), {type:'password',disabled:false,name:'secret',value:'',form,
    selectionStart:1,selectionEnd:3, setSelectionRange(a,b){assert.deepEqual([a,b],[1,3]);},
    closest(selector){return selector==='#protocol-ssh'?panel:selector==='.password-wrap'?wrap:null;},
    replaceWith(el){wrap=el;}, hasAttribute(attr){return attr==='data-ssh-password';}});
vm.runInNewContext(src.slice(src.indexOf('function attachCredentialToggle'),src.indexOf("document.querySelectorAll('input[type=\"password\"]')"))+
    'attachCredentialToggle(input);attachCredentialToggle(input);',{input,document,window,queueMicrotask});
assert.equal(wrap.children.length,2);
const eye=wrap.children[1];
assert.equal(eye.disabled,true);
input.value='example';
input.emit('input');
assert.equal(eye.disabled,false);
for(const [target,event] of [[eye,'click'],[form.elements.auth_method,'change'],[panel,'toggle'],[window,'hashchange'],[form,'submit'],[window,'pagehide']]){
    eye.emit('click');
    assert.equal(input.type,'text');
    assert.equal(eye['aria-label'],'Hide password');
    target.emit(event);
    assert.equal(input.type,'password');
    assert.equal(input.value,'example');
    assert.equal(eye['aria-pressed'],'false');
}
eye.emit('click');
input.value='';
input.emit('input');
assert.equal(input.type,'password');
assert.equal(eye.disabled,true);
console.log('PASS SSH eye, value preservation, duplicate prevention and automatic masking');
