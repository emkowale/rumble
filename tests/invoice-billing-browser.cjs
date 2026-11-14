// Authenticated, read-only layout comparison. All POST requests are blocked.
// RUMBLE_TEST_AUTH points to a local temporary login-cookie JSON.
const {chromium}=require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fs=require('fs'),assert=require('assert/strict');
(async()=>{
const origin=process.env.RUMBLE_TEST_ORIGIN || 'https://thebeartraxs.com';
const orderId=process.env.RUMBLE_TEST_ORDER || '44166',invoiceId=process.env.RUMBLE_TEST_INVOICE || '44819';
const auth=JSON.parse(fs.readFileSync(process.env.RUMBLE_TEST_AUTH));
const browser=await chromium.launch({executablePath:'/usr/bin/google-chrome',headless:true,args:['--no-sandbox']});
try {
const context=await browser.newContext({viewport:{width:1440,height:1100}});
await context.addCookies([{name:auth.name,value:auth.value,domain:new URL(origin).hostname,path:'/',httpOnly:true,secure:true}]);
const errors=[];let writes=0;
await context.route('**/*',route=>{if(route.request().method()==='POST'){
const action=new URLSearchParams(route.request().postData()||'').get('action')||'';
if(route.request().url().includes('admin-post.php') || /^(rumble_save_new_order|rumble_invoice_billing_save|rumble_update_order_status)$/.test(action))writes++;
return route.abort();}return route.continue();});
const page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));
const reference=await context.newPage();reference.on('pageerror',e=>errors.push(e.message));
await reference.goto(origin+'/rumble/new-order/?repeat_order_id='+orderId,{waitUntil:'networkidle'});
await page.goto(origin+'/rumble/invoice/?invoice_id='+invoiceId+'&edit_billing=1',{waitUntil:'networkidle'});
assert.equal(await page.locator('#rumble-new-order-title').innerText(),'Edit Customer Info');
// Match the requested additional Cancel action while comparing the shared form layout.
await reference.locator('.rumble-section-head .rumble-order-actions').evaluate(actions=>{const cancel=document.createElement('a');cancel.className='rumble-edit-order-link';cancel.href='#';cancel.textContent='Cancel';actions.appendChild(cancel);});
for(const selector of ['.rumble-section-head .rumble-order-actions','.rumble-order-actions-bottom']) {
assert.equal(await page.locator(selector).getByRole('button',{name:'Save',exact:true}).count(),1);
assert.equal(await page.locator(selector).getByRole('link',{name:'Cancel',exact:true}).count(),1);
}
await Promise.all([page.evaluate(()=>document.fonts.ready.then(()=>true)),reference.evaluate(()=>document.fonts.ready.then(()=>true))]);
async function layout(p){return p.locator('.rumble-order-screen').evaluate(screen=>{
const origin=screen.getBoundingClientRect();const result={};
for(const selector of ['.rumble-order-header','.rumble-section-head','.rumble-order-meta','.rumble-order-grid','[name="company"]','[name="job_name"]','[name="buyer_first"]','[name="billing_street"]','[name="billing_state"]','[name="phone"]','[name="email"]','[name="ship_to"]','[name="shipping_state"]']){
const el=screen.querySelector(selector),r=el.getBoundingClientRect(),c=getComputedStyle(el);
result[selector]={x:Math.round(r.x-origin.x),y:Math.round(r.y-origin.y),width:Math.round(r.width),height:Math.round(r.height),font:c.font,padding:c.padding,border:c.border,borderRadius:c.borderRadius,background:c.backgroundColor,color:c.color};
}return result;});}
for(const width of [1440,390]){
await page.setViewportSize({width,height:1100});await reference.setViewportSize({width,height:1100});
await page.bringToFront();
await page.waitForTimeout(450); // Let the theme's 300ms control transitions finish in the active tab.
const actual=await layout(page);
await reference.bringToFront();
await reference.waitForTimeout(450);
const expected=await layout(reference);

const differences={};for(const key of Object.keys(actual)){if(JSON.stringify(actual[key])!==JSON.stringify(expected[key]))differences[key]={actual:actual[key],expected:expected[key]};}
assert.deepEqual(differences,{},'Top-half layout/styles differ at '+width+': '+JSON.stringify(differences));
// Layout and computed-style assertions above verify the full top half.
assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'Horizontal overflow');
}
assert.equal(await page.locator('[data-rumble-customer-info]').locator('.rumble-items-fieldset,textarea').count(),0,'Editor must omit items and notes');
assert.equal(await page.locator('[name="shipping_street"]').isDisabled(),true);
assert.equal(await page.locator('[name="company"]').isEditable(),true);
await page.bringToFront();
await page.locator('[name="phone"]').fill('5551234567');
assert.equal(await page.locator('[name="phone"]').inputValue(),'555-123-4567');
assert.equal(await page.locator('[data-rumble-customer-info]').evaluate(form=>form.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}))),true,'Native save must not be intercepted');
assert.deepEqual(errors,[]);assert.equal(writes,0,'No order or invoice save requests should be sent');
console.log('PASS: authenticated desktop/mobile layouts and computed styles match reference; shipping locked, billing editable, items/notes omitted; no saves sent.');
}finally{await browser.close();}
})().catch(e=>{console.error(e.message);process.exit(1);});
