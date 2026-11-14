// Exercise the actual front-end chart handler without loading WordPress.
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
function point(value) {
  return {dataset:{queueValue:String(value)}, attrs:{}, setAttribute(k,v){this.attrs[k]=String(v);}};
}
function panel(values) {
  const groups = values.map(value => ({style:{}, points:[point(value)], querySelectorAll(){return this.points;}}));
  const toggles = groups.map((_,i) => ({checked:true, dataset:{rumbleQueueToggle:String(i)}, addEventListener(_,fn){this.change=fn;}}));
  const ticks = Array.from({length:5}, (_,i) => ({dataset:{queueTick:String(i)}}));
  const line = {dataset:{queueFrom:String(values[0]),queueTo:'0'}, attrs:{},setAttribute(k,v){this.attrs[k]=String(v);}};
  return {groups,toggles,ticks,line,
    querySelector(selector){return groups[Number(selector.match(/"(\d+)"/)[1])];},
    querySelectorAll(selector){
      if(selector === '[data-rumble-queue-toggle]') return toggles;
      if(selector === '[data-queue-tick]') return ticks;
      if(selector === '[data-queue-value]') return groups.flatMap(g=>g.points);
      if(selector === '[data-queue-from]') return [line];
      throw new Error(selector);
    }};
}
const first = panel([12,6,3]);
const second = panel([24,4,2]);
const small = panel([8,0.2,0.1]);
const handlers = {};
const source = fs.readFileSync(__dirname+'/../assets/front.js','utf8');
const marker = '// Queue line visibility and scaling are local to each report graph.';
assert(source.includes(marker));
vm.runInNewContext(source.slice(source.indexOf(marker)), {
  document:{readyState:'complete',querySelectorAll(){return [first,second,small];}},
  window:{addEventListener(event,fn){(handlers[event] ||= []).push(fn);}}
});
assert.equal(first.ticks[4].textContent,'12.45');
first.toggles[0].checked=false;
first.toggles[0].change();
assert.equal(first.groups[0].style.display,'none');
assert.equal(first.groups[0].points[0].attrs.tabindex,'-1');
assert.equal(first.ticks[4].textContent,'6.15');
assert(Math.abs(Number(first.groups[1].points[0].attrs.cy) - 44.63636) < 0.001);
assert.equal(second.ticks[4].textContent,'25.1');
first.toggles.forEach(t=>{t.checked=false;t.change();});
assert.equal(first.ticks[4].textContent,'1');
first.groups.forEach(g=>assert.equal(g.style.display,'none'));
first.toggles.forEach(t=>{t.checked=true;t.change();});
assert.equal(first.ticks[4].textContent,'12.45');
assert(Math.abs(Number(first.line.attrs.y1) - 44.63636) < 0.001);
assert(Number(first.line.attrs.y2) > 205); // Hidden series may be outside the visible scale.
first.groups.forEach(g=>assert.equal(g.points[0].attrs.tabindex,'0'));
first.toggles[0].checked=false;
handlers.pageshow.forEach(fn=>fn());
assert.equal(first.ticks[4].textContent,'6.15');
console.log('Passed queue line visibility, rescaling, all-off, restore, independent panels and Back restoration checks.');

small.toggles[0].checked = false;
small.toggles[0].change();
assert.equal(small.ticks[0].textContent,'0.095');
assert.equal(small.ticks[4].textContent,'0.205');
assert(Number(small.groups[1].points[0].attrs.cy) < 50);
assert(Number(small.groups[2].points[0].attrs.cy) > 190);
small.toggles[2].checked = false;
small.toggles[2].change();
assert.equal(small.ticks[0].textContent,'0.19');
assert.equal(small.ticks[4].textContent,'0.21');
console.log('Passed tighter visible ranges, fractional days and single-value scaling.');
