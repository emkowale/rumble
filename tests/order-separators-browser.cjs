// Authenticated live editor checks. No save requests are allowed.
// Set RUMBLE_TEST_AUTH to a local JSON containing a temporary login cookie.
const {chromium}=require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fs=require('fs'),assert=require('assert/strict');
(async()=>{
 const auth=JSON.parse(fs.readFileSync(process.env.RUMBLE_TEST_AUTH));
 const browser=await chromium.launch({executablePath:'/usr/bin/google-chrome',headless:true,args:['--no-sandbox']});
 try {
 const context=await browser.newContext({viewport:{width:1440,height:1000}});
 await context.addCookies([{name:auth.name,value:auth.value,domain:new URL(auth.url).hostname,path:'/',httpOnly:true,secure:true}]);
 const page=await context.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
 let saveAttempts=0;
 await page.route('**/admin-ajax.php',async route=>{
   const body=route.request().postData()||'';
   if (/action=rumble_save_new_order/.test(body)) {saveAttempts++;return route.abort();}
   return route.continue();
 });
 await page.goto('https://thebeartraxs.com/rumble/new-order/?order_id=44696',{waitUntil:'networkidle'});
 const form=page.locator('.rumble-order-form');await form.waitFor();
 const pieces=page.locator('[data-rumble-total-pieces]');
 assert.equal(await pieces.textContent(),'32');
 const rows=form.locator('.rumble-items-row:not(.rumble-items-head)');
 assert.equal(await form.locator('[data-rumble-convert-separator]').count(),0);
 assert.equal(await page.getByRole('button',{name:'Add Separator',exact:true}).count(),0);
 const source=rows.nth(1);
 const sourceDescription=await source.locator('textarea').inputValue();
 const blue=source.locator('[data-rumble-add-separator]'),green=source.locator('[data-rumble-duplicate-row]');
 const blueBox=await blue.boundingBox(),greenBox=await green.boundingBox();
 assert.ok(blueBox.y+blueBox.height<=greenBox.y);
 assert.equal(blueBox.x,greenBox.x);
 assert.deepEqual([blueBox.width,blueBox.height],[greenBox.width,greenBox.height]);
 assert.equal(await blue.textContent(),'+');
 const edges=await source.evaluate(row=>Array.from(row.children).filter(n=>getComputedStyle(n).display!=='none').map(n=>({tag:n.tagName,top:n.getBoundingClientRect().top,bottom:n.getBoundingClientRect().bottom})));
 assert.ok(Math.max(...edges.map(n=>n.bottom))-Math.min(...edges.map(n=>n.bottom))<2,JSON.stringify(edges));
 await blue.click();
 const added=form.locator('.is-separator').first();
 assert.equal(await added.evaluate(n=>n.previousElementSibling.querySelector('textarea').value),sourceDescription);
 await added.locator('textarea').fill('Finishing instructions');
 assert.equal(await pieces.textContent(),'32');
 const savedFields=await added.evaluate(row=>Array.from(row.querySelectorAll('[name]')).filter(n=>!n.disabled).map(n=>n.name.replace(/^items\[\d+\]/,'')));
 assert.deepEqual(savedFields.sort(),['[description]','[row_type]']);
 // Existing pointer drag moves the separator through the same row-order code.
 const handle=added.locator('[data-rumble-drag-row]');await handle.scrollIntoViewIfNeeded();
 const box=await handle.boundingBox();await page.mouse.move(box.x+box.width/2,box.y+box.height/2);await page.mouse.down();await page.mouse.move(box.x+box.width/2,box.y-100,{steps:15});await page.mouse.up();
 assert.equal(await form.locator('.is-separator').count(),1);
 await page.screenshot({path:'/tmp/rumble-separators-desktop.png',fullPage:true});
 await page.setViewportSize({width:390,height:844});
 await page.locator('[data-rumble-add-separator]').first().scrollIntoViewIfNeeded();
 assert.ok(await page.locator('[data-rumble-add-separator]').first().isVisible());
 await page.screenshot({path:'/tmp/rumble-separators-mobile.png',fullPage:true});
 // Identify by textarea value after moving.
 const deleteIndex=await rows.evaluateAll(nodes=>nodes.findIndex(n=>n.querySelector('textarea')?.value==='Finishing instructions'));
 await rows.nth(deleteIndex).locator('[data-rumble-delete-row]').click();
 await page.getByRole('dialog').getByRole('button',{name:'Yes',exact:true}).click();
 assert.equal(await form.locator('.is-separator').count(),0);
 assert.equal(await pieces.textContent(),'32');assert.equal(saveAttempts,0);assert.deepEqual(errors,[]);
 console.log('PASS: Live blue + insertion, aligned cell borders, unchanged products and totals, drag, delete, and mobile controls. No order saved.');
 } finally {await browser.close();}
})();
