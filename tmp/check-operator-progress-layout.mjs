import {chromium} from './feeder-kmz-qa/node_modules/playwright-core/index.mjs';
import {JSDOM} from './mdb-entry-qa/node_modules/jsdom/lib/api.js';
import fs from 'node:fs/promises';
const dom = new JSDOM(await fs.readFile('tmp/operator-progress-preview.html', 'utf8'));
const content = dom.window.document.querySelector('.operator-progress').outerHTML;
const styles = await Promise.all(['app.css', 'mdb-operator-progress.css'].map(name => fs.readFile(`public/css/${name}`, 'utf8')));
const html = `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>${styles.join('\n')}body{padding:20px}</style></head><body>${content}</body></html>`;
const browser = await chromium.launch({executablePath:'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',headless:true,args:['--disable-gpu']});
const page = await browser.newPage();
for(const width of [1440,390,320]) {
    await page.setViewportSize({width,height:1000});
    await page.setContent(html);
    await page.locator('.op-detail').first().evaluate(element => element.open = true).catch(()=>{});
    const result = await page.evaluate(()=>({overflow:document.documentElement.scrollWidth>innerWidth, cards:document.querySelectorAll('.op-person').length, filterButtonHeight:document.querySelector('.op-filter-fields button').getBoundingClientRect().height}));
    console.log(width, result);
    if(result.overflow || result.filterButtonHeight<44)throw new Error('Responsive layout failed');
    await page.screenshot({path:`tmp/operator-progress-${width}.png`,fullPage:true});
}
await browser.close();
dom.window.close();
