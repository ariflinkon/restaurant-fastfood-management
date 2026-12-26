// Name, colour and icon of the Android app as the super admin saved them: node brand.mjs https://…/resto
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
const base = (process.argv[2] ?? '').replace(/\/$/, '')
if (!base) throw new Error('Say which server: node brand.mjs https://…/resto')
const answer = await fetch(`${base}/api/door`, { headers: { Accept: 'application/json', 'X-Resto': '1' } })
if (!answer.ok) throw new Error(`The brand did not come: HTTP ${answer.status}`)
const { brand } = await answer.json()
const at = (path) => new URL(path, import.meta.url)
const change = (path, swaps) => { let text = readFileSync(at(path), 'utf8'); for (const [find, put] of swaps) text = text.replace(find, () => put); writeFileSync(at(path), text) }
const name = brand.name.replace(/[<>&"'\\]/g, '').trim(), main = brand.colours.main, res = 'android/app/src/main/res/'
if (!name || !/^#[0-9a-f]{6}$/i.test(main)) throw new Error('The brand is not whole')
change(`${res}values/strings.xml`, ['app_name', 'title_activity_main'].map((k) => [new RegExp(`<string name="${k}">.*?</string>`), `<string name="${k}">${name}</string>`]))
change(`${res}values/colors.xml`, [[/<color name="brand">.*?<\/color>/, `<color name="brand">${main}</color>`]])
change('capacitor.config.ts', [[/appName: '.*?'/, `appName: '${name}'`]])
// The admin of the shop draws every icon as a PNG of 512 pixels. Without an icon the sign of the product stays, in the colour above.
if (brand.pictures.icon && brand.pictures.app) {
  const file = await fetch(brand.pictures.app)
  if (!file.ok) throw new Error(`The icon did not come: HTTP ${file.status}`)
  mkdirSync(at(`${res}drawable-nodpi`), { recursive: true })
  writeFileSync(at(`${res}drawable-nodpi/brand_icon.png`), Buffer.from(await file.arrayBuffer()))
  for (const icon of ['ic_launcher', 'ic_launcher_round']) writeFileSync(at(`${res}mipmap-anydpi-v26/${icon}.xml`), `<?xml version="1.0" encoding="utf-8"?>
<adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">
    <background android:drawable="@android:color/white" />
    <foreground><inset android:drawable="@drawable/brand_icon" android:inset="22%" /></foreground>
</adaptive-icon>
`)
}
console.log(`${name}, ${main}${brand.pictures.icon ? ', own icon' : ''}`)
