<?php
declare(strict_types=1);

// NEU – hängt die Vue-Seite in "Persönliche Einstellungen" ein (ISettings VORHANDEN).

namespace OCA\ContactToDates\Settings;

use OCA\ContactToDates\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;
use OCP\Util;

class Personal implements ISettings {
	public function getForm(): TemplateResponse {
		Util::addScript(Application::APP_ID, Application::APP_ID . '-main');   // js/contact_to_dates-main.mjs (Vite-Build)
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-main');    // css/contact_to_dates-main.css
		Util::addTranslations(Application::APP_ID);                           // l10n/<sprache>.js (0.3.0)
		return new TemplateResponse(Application::APP_ID, 'personal');
	}

	public function getSection(): string {
		return Application::APP_ID;   // eigene Sektion, siehe PersonalSection
	}

	public function getPriority(): int {
		return 50;
	}
}
