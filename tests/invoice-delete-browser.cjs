// Authenticated UI checks. Delete responses are mocked; no invoice is deleted.
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const fs=require('fs'),assert=require('assert/strict');
(async()=>{
 const auth=JSON.parse(fs.readFileSync(process.env.RUMBLE_TEST_AUTH));
 const origin=process.env.RUMBLE_TEST_ORIGIN||'https://thebeartraxs.com';
 const invoiceId=process.env.RUMBLE_TEST_INVOICE||'44819';
 const browser=await chromium.launch({executablePath:'/usr/bin/google-chrome',headless:true,args:['--no-sandbox']});
 try {
 const context=await browser.newContext({viewport:{width:1440,height:1100}});
 await context.addCookies([{name:auth.name,value:auth.value,domain:new URL(origin).hostname,path:'/',httpOnly:true,secure:true}]);
 let calls=0,mode='failure',release;
 await context.route('**/admin-ajax.php',async route=>{
   const body=new URLSearchParams(route.request().postData()||'');
   if(body.get('action')!=='rumble_delete_invoice')return route.abort();
   calls++;assert.equal(body.get('invoice_id'),invoiceId);assert.ok(body.get('nonce'));
   if(mode==='hold')await new Promise(resolve=>release=resolve);
   const success=mode==='success';
   return route.fulfill({status:success?200:400,contentType:'application/json',body:JSON.stringify(success?{success:true,data:{redirect_url:origin+'/__rumble_delete_ui_test'}}:{success:false,data:{message:'Mock deletion failed'}})});
 });
 await context.route('**/__rumble_delete_ui_test',route=>route.fulfill({body:'Mock deletion succeeded. No invoice changed.',contentType:'text/plain'}));
 const page=await context.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.goto(origin+'/rumble/invoice/?invoice_id='+invoiceId,{waitUntil:'networkidle'});
 const button=page.locator('[data-rumble-delete-invoice]');await button.waitFor();
 assert.equal(await button.evaluate(b=>b.previousElementSibling.hasAttribute('data-rumble-send-invoice')),true);
 for(const width of [1440,390]){
   await page.setViewportSize({width,height:1100});await page.bringToFront();await page.waitForTimeout(400);
   const styles=await page.evaluate(()=>{
     function style(selector){const el=document.querySelector(selector),c=getComputedStyle(el);return {height:c.height,padding:c.padding,font:c.font,border:c.border,borderRadius:c.borderRadius,color:c.color,background:c.background};}
     return [style('[data-rumble-send-invoice]'),style('[data-rumble-delete-invoice]')];
   });assert.deepEqual(styles[0],styles[1]);
 }
 await button.click();const dialog=page.locator('.rumble-dialog-backdrop');await dialog.waitFor();
 await page.keyboard.press('Escape');assert.equal(await dialog.count(),1);
 await dialog.click({position:{x:1,y:1}});assert.equal(await dialog.count(),1);
 await page.locator('[data-rumble-confirm-no]').click();assert.equal(calls,0);assert.equal(await button.isEnabled(),true);
 await button.click();await page.locator('[data-rumble-confirm-yes]').click();
 await page.getByText('Mock deletion failed',{exact:true}).waitFor();
 assert.equal(calls,1);assert.equal(await button.isEnabled(),true);
 assert.equal(await page.locator('body').evaluate(el=>el.classList.contains('rumble-is-busy')),false);
 await page.locator('[data-rumble-dialog-close]').click();
 mode='hold';await button.click();await page.locator('[data-rumble-confirm-yes]').click();
 await page.waitForFunction(()=>document.body.classList.contains('rumble-is-busy'));
 assert.equal(await button.isDisabled(),true);
 await button.dispatchEvent('click');assert.equal(calls,2);
 mode='success';release();await page.waitForURL('**/__rumble_delete_ui_test');
 assert.equal(calls,2);assert.deepEqual(errors,[]);
 console.log('PASS: Delete adjacent to Send with matching desktop/mobile styles; explicit confirmation, Cancel, failure recovery, Working overlay, duplicate prevention and mocked success. No invoices deleted.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exit(1);});
