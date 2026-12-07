<?php
declare(strict_types=1);

// NEU (Gerüst aus nextcloud/app_template)
// Verbindet die vorhandenen DAV-Events mit unserem Listener.

namespace OCA\ContactToDates\AppInfo;

use OCA\ContactToDates\Listener\CardListener;
use OCA\DAV\Events\AddressBookDeletedEvent;       // VORHANDEN (DAV-App, seit NC 20)
use OCA\DAV\Events\AddressBookShareUpdatedEvent;  // VORHANDEN (seit NC 20)
use OCA\DAV\Events\CardCreatedEvent;              // VORHANDEN
use OCA\DAV\Events\CardDeletedEvent;              // VORHANDEN
use OCA\DAV\Events\CardMovedEvent;                // VORHANDEN in neueren Versionen (Registrierung per Name ist auch ohne die Klasse unschädlich)
use OCA\DAV\Events\CardUpdatedEvent;              // VORHANDEN
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
	public const APP_ID = 'contact_to_dates';
	public const CALENDAR_URI = 'contact_to_dates';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		// Dieselben drei Events, auf die auch OCA\DAV\Listener\BirthdayListener hört
		$context->registerEventListener(CardCreatedEvent::class, CardListener::class);
		$context->registerEventListener(CardUpdatedEvent::class, CardListener::class);
		$context->registerEventListener(CardDeletedEvent::class, CardListener::class);
		// Strukturänderungen (0.2.0). Registrierung per Klassenname ist auch dann
		// unschädlich, wenn es ein Event in dieser Version nicht gibt.
		$context->registerEventListener(AddressBookDeletedEvent::class, CardListener::class);
		$context->registerEventListener(AddressBookShareUpdatedEvent::class, CardListener::class);
		$context->registerEventListener(CardMovedEvent::class, CardListener::class);
	}

	public function boot(IBootContext $context): void {
	}
}
