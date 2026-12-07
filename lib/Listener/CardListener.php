<?php
declare(strict_types=1);

// ADAPTIERT nach OCA\DAV\Listener\BirthdayListener (Karten-Events) und
// OCA\DAV\Listener\AddressbookListener (Adressbuch-Events).
//
// Karten-Events → schneller Einzelabgleich.
// Struktur-Events (Adressbuch gelöscht, Freigabe geändert, Kontakt verschoben)
// → Voll-Abgleich der betroffenen Nutzer über einen QueuedJob.
//
// Getter von CardMovedEvent und AddressBookShareUpdatedEvent sind für NC 35
// nicht am Quelltext bestätigt → nur per method_exists() genutzt. Fehlen sie,
// werden alle aktiven Nutzer neu abgeglichen (langsamer, aber korrekt).

namespace OCA\ContactToDates\Listener;

use OCA\ContactToDates\Service\SafeLog;
use OCA\ContactToDates\Service\SyncService;
use OCA\DAV\Events\AddressBookDeletedEvent;
use OCA\DAV\Events\AddressBookShareUpdatedEvent;
use OCA\DAV\Events\CardCreatedEvent;
use OCA\DAV\Events\CardDeletedEvent;
use OCA\DAV\Events\CardMovedEvent;
use OCA\DAV\Events\CardUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/** @template-implements IEventListener<Event> */
class CardListener implements IEventListener {
	public function __construct(
		private SyncService $sync,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		try {
			// instanceof mit einer in dieser NC-Version nicht vorhandenen Klasse ist
			// einfach false (kein Fehler)
			if ($event instanceof CardCreatedEvent || $event instanceof CardUpdatedEvent) {
				$card = $event->getCardData();               // ['uri' => …, 'carddata' => …]
				$this->sync->onCardChanged($event->getAddressBookId(), $card['uri'], $card['carddata']);
			} elseif ($event instanceof CardDeletedEvent) {
				$card = $event->getCardData();
				$this->sync->onCardDeleted($event->getAddressBookId(), $card['uri']);
			} elseif ($event instanceof AddressBookDeletedEvent) {
				// Buch ist (gleich) weg → Owner und Freigaben aus dem Event nehmen
				$owner = $event->getAddressBookData()['principaluri'] ?? null;
				$this->sync->onStructureChanged([], [
					$owner !== null ? [$owner] : [],
					$event->getShares(),
				]);
			} elseif ($event instanceof AddressBookShareUpdatedEvent) {
				$this->sync->onStructureChanged(
					$this->ids($event, ['getAddressBookId']),
					$this->lists($event, ['getOldShares', 'getAdded', 'getRemoved']),  // Removed = entzogen
				);
			} elseif ($event instanceof CardMovedEvent) {
				// beide Richtungen: Quelle (Termin weg) und Ziel (Termin neu)
				$this->sync->onStructureChanged(
					$this->ids($event, ['getSourceAddressBookId', 'getTargetAddressBookId']),
					$this->lists($event, ['getSourceShares', 'getTargetShares']),
				);
			}
		} catch (\Throwable $e) {
			// Ein Fehler hier darf das Speichern des Kontakts nie verhindern
			$this->logger->error('contact_to_dates: event handling failed', SafeLog::context($e, $event::class));
		}
	}

	/** @return int[] */
	private function ids(Event $event, array $getters): array {
		$out = [];
		foreach ($getters as $g) {
			if (method_exists($event, $g)) {
				$out[] = (int)$event->$g();
			}
		}
		return $out;
	}

	/** @return array[] */
	private function lists(Event $event, array $getters): array {
		$out = [];
		foreach ($getters as $g) {
			if (method_exists($event, $g) && is_array($v = $event->$g())) {
				$out[] = $v;
			}
		}
		return $out;
	}
}
