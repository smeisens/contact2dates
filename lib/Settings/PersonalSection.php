<?php
declare(strict_types=1);

// NEU – eigener Menüpunkt in "Persönliche Einstellungen" (IIconSection VORHANDEN).
// Sicherer als eine fremde Sektion, deren ID sich zwischen Versionen ändern kann.

namespace OCA\ContactToDates\Settings;

use OCA\ContactToDates\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

class PersonalSection implements IIconSection {
	public function __construct(
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'Contact2Dates';   // Produktname, nicht übersetzt (wie im App Store)
	}

	public function getPriority(): int {
		return 80;
	}

	public function getIcon(): string {
		return $this->urlGenerator->imagePath('core', 'places/calendar.svg');
	}
}
