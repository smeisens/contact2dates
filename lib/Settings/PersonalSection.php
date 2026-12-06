<?php
declare(strict_types=1);

// NEU – eigener Menüpunkt in "Persönliche Einstellungen" (IIconSection VORHANDEN).
// Sicherer als eine fremde Sektion, deren ID sich zwischen Versionen ändern kann.

namespace OCA\ContactDates\Settings;

use OCA\ContactDates\AppInfo\Application;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

class PersonalSection implements IIconSection {
	public function __construct(
		private IURLGenerator $urlGenerator,
		private IL10N $l,                     // VORHANDEN: Übersetzung in der Sprache des Nutzers
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l->t('Birthdays & anniversaries');
	}

	public function getPriority(): int {
		return 80;
	}

	public function getIcon(): string {
		return $this->urlGenerator->imagePath('core', 'places/calendar.svg');
	}
}
