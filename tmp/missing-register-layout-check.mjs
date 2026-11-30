import {chromium} from './feeder-kmz-qa/node_modules/playwright-core/index.mjs';
import fs from 'node:fs/promises';
const root = process.cwd();
let html = await fs.readFile('tmp/missing-register-preview.html', 'utf8');
const styles = await Promise.all(['app.css', 'mdb-workflow.css', 'mdb-missing-transformers.css'].map(name => fs.readFile(`public/css/${name}`, 'utf8')));
const content = html.match(/<div class="mdb-workflow missing-register">[\s\S]*?<\/section>/)[0] + '</div>';
html = `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>${styles.join('\n')}body{padding:24px}</style></head><body>${content}</body></html>`;
const browser = await chromium.launch({executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', headless: true, args: ['--disable-gpu']});
const page = await browser.newPage();
for (const width of [1720, 390]) {
    await page.setViewportSize({width, height: 1000});
    await page.setContent(html);
    const measurements = await page.evaluate(() => {
        const field = document.querySelector('.missing-completion-form textarea');
        const button = document.querySelector('.missing-completion-form button');
        const box = field.getBoundingClientRect();
        return {fieldWidth: box.width, fieldHeight: box.height, buttonBelowField: button.getBoundingClientRect().top >= box.bottom, pageOverflow: document.documentElement.scrollWidth > window.innerWidth};
    });
    console.log(width, measurements);
    await page.screenshot({path: `${root}/tmp/missing-register-${width}.png`, fullPage: true});
    if (measurements.fieldWidth < 230 || measurements.fieldHeight < 100 || !measurements.buttonBelowField || measurements.pageOverflow) throw new Error('Layout check failed');
}
await browser.close();
