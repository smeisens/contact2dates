// Nach dem Muster von nextcloud/app_template.
// Ergebnis: js/contact_to_dates-main.mjs und css/contact_to_dates-main.css
// (Namen aus der App-ID in appinfo/info.xml + Einstiegspunkt "main").
import { createAppConfig } from '@nextcloud/vite-config'
import { join, resolve } from 'node:path'

export default createAppConfig({
	main: resolve(join('src', 'main.js')),
}, {
	createEmptyCSSEntryPoints: true,   // CSS-Datei immer erzeugen → Util::addStyle findet sie
	extractLicenseInformation: true,
	thirdPartyLicense: false,
})
