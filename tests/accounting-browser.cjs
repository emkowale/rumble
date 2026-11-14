// Opt-in live check using short-lived cookies in RUMBLE_ACCOUNTING_AUTH_JSON.
// Saves the electric account unchanged; creates no financial transactions.
const {chromium}=require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fs=require('fs'),assert=require('assert/strict');
(async()=>{
 const auth=JSON.parse(fs.readFileSync(process.env.RUMBLE_ACCOUNTING_AUTH_JSON));
 const browser=await chromium.launch({executablePath:'/usr/bin/google-chrome',headless:true,args:['--no-sandbox']});
 const context=await browser.newContext();await context.addCookies([{name:auth.name,value:auth.value,domain:new URL(auth.url).hostname,path:'/',httpOnly:true,secure:true}]);
 await context.addCookies([{name:auth.admin_name,value:auth.admin_value,domain:new URL(auth.url).hostname,path:'/',httpOnly:true,secure:true}]);
 await context.addCookies([{name:auth.auth_name,value:auth.auth_value,domain:new URL(auth.url).hostname,path:'/',httpOnly:true,secure:true}]);
 const page=await context.newPage();const errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.goto(auth.url,{waitUntil:'networkidle'});assert.equal(await page.locator('h1').innerText(),'Accounting');
 assert.equal(await page.locator('.rumble-office-menu').getByText('Accounting',{exact:true}).count(),1);
 assert.ok(await page.locator('.rumble-accounting-summary').innerText().then(x=>x.includes('$120,700.00')&&x.includes('$14,597.92')));
 for(const width of [1440,390]){
  await page.setViewportSize({width,height:900});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
  const form=page.locator('form').first();const a=await form.locator('input[type=date]').evaluate(n=>{const s=getComputedStyle(n);return {height:s.height,radius:s.borderRadius}});
  assert.equal(a.height,'44px');assert.equal(a.radius,'8px');
  await page.screenshot({path:`/tmp/rumble-accounting-${width}.png`,fullPage:true});
 }
 // Save an unchanged existing expense: exercises nonce, persistence and redirect without adding financial entries.
 const card=page.locator('article').filter({has:page.getByRole('heading',{name:'electric',exact:true})});
 await card.locator('summary').click();await Promise.all([page.waitForURL(/saved=1/),card.getByRole('button',{name:'Save account',exact:true}).click()]);
 assert.ok(await page.getByRole('status').filter({hasText:'Accounting saved.'}).count());
 // Server-side validation must reject future actual payments, even if sent outside the form.
 const result=await page.evaluate(async()=>{
  const f=document.querySelector('form');const p=new URLSearchParams(new FormData(f));p.set('account','dtg');p.set('kind','payment');p.set('date','2099-01-01');p.set('amount','1');p.set('notes','Rejected validation probe');
  const r=await fetch(f.getAttribute('action'),{method:'POST',body:p});return {status:r.status,text:await r.text()};
 });assert.equal(result.status,400);assert.ok(result.text.includes('Future payments'));
 const anon=await browser.newPage();await anon.goto(auth.url);assert.ok(!await anon.locator('.rumble-accounting').count());await anon.close();
 assert.deepEqual(errors,[]);console.log('Live accounting: Eric navigation, totals, unchanged-account save, future-date rejection, anonymous gate, desktop/mobile layout and computed date styling passed.');
 await browser.close();
})().catch(e=>{console.error(e);process.exit(1)});
