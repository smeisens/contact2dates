<?php
declare(strict_types=1);

// NEU – JSON-Endpunkte für die Einstellungsseite.
// Routen per Attribut (VORHANDEN ab NC 29), keine routes.php nötig.
//   GET  /apps/contact_to_dates/settings
//   PUT  /apps/contact_to_dates/settings
//   POST /apps/contact_to_dates/preview     (0.3.0) Titelvorschau + Prüfung einer Vorlage
//   GET  /apps/contact_to_dates/labels      (0.4.0) Übersicht der iPhone-Etiketten

namespace OCA\ContactToDates\Controller;

use OCA\ContactToDates\AppInfo\Application;
use OCA\ContactToDates\Service\Defaults;
use OCA\ContactToDates\Service\LabelMap;
use OCA\ContactToDates\Service\SettingsService;
use OCA\ContactToDates\Service\TitleRenderer;
use OCA\DAV\CardDAV\CardDavBackend;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

class SettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private SettingsService $settings,
		private CardDavBackend $cardDav,
		private ?string $userId,            // vom AppFramework injiziert (null = nicht angemeldet)
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/settings')]
	public function get(): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		return new JSONResponse([
			'settings' => $this->settings->get($this->userId),
			'status' => $this->settings->getStatus($this->userId),
			'addressbooks' => $this->addressBooks(),
			'defaultTemplates' => Defaults::templates($this->settings->language($this->userId)),
		]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/settings')]
	public function update($settings = null): JSONResponse {   // bewusst ohne Typ: Prüfung im Service
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$allowed = array_column($this->addressBooks(), 'id');
		try {
			$saved = $this->settings->set($this->userId, $settings, $allowed);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse([
			'settings' => $saved,
			'status' => $this->settings->getStatus($this->userId),
		]);
	}

	/**
	 * Vorschau einer Titelvorlage mit Beispielkontakt, für beide Modi.
	 * Antwortet 400 mit Fehlertext, wenn die Vorlage ungültig ist. So sieht der
	 * Nutzer den Fehler schon beim Tippen.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/preview')]
	public function preview($template = null, $type = null): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		if (!is_string($template) || !in_array($type, Defaults::TYPES, true)) {
			return new JSONResponse(['message' => 'invalid request'], Http::STATUS_BAD_REQUEST);
		}
		$error = TitleRenderer::validate($template);
		if ($error !== null) {
			return new JSONResponse(['message' => $error], Http::STATUS_BAD_REQUEST);
		}
		$lang = $this->settings->language($this->userId);
		$since = ['BDAY' => 1980, 'ANNIVERSARY' => 2004, 'DEATHDATE' => 2015, 'X-ABDATE' => 2010][$type];
		$age = (int)date('Y') - $since;
		// Beispiel: bei eigenen Datumsfeldern ein iPhone-Etikett, sonst ein Nextcloud-Feld ({customlabel} leer)
		$custom = $type === 'X-ABDATE' ? Defaults::example($lang)['label'] : '';
		$values = ['label' => $custom !== '' ? $custom : Defaults::typeLabel($type, $lang), 'customlabel' => $custom]
			+ Defaults::example($lang) + ['year' => (string)$since];
		return new JSONResponse([
			'recurring' => TitleRenderer::render($template, $values + ['age' => '', 'ordinal' => '']),
			'yearly' => TitleRenderer::render($template, $values + ['age' => (string)$age, 'ordinal' => TitleRenderer::ordinal($age, $lang)]),
		]);
	}

	/**
	 * Alle Etiketten von iPhone-Datumsfeldern in den gewählten Adressbüchern
	 * (ist keines gewählt: in allen), mit Anzahl, Beispielkontakt, aktueller
	 * Zuordnung und Vorschlag. Bereits zugeordnete Etiketten, die nicht mehr
	 * vorkommen, werden mit Anzahl 0 mitgeliefert.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/labels')]
	public function labels(): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$s = $this->settings->get($this->userId);
		$lang = $this->settings->language($this->userId);
		$books = array_column($this->addressBooks(), 'id');
		if ($s['addressbooks'] !== []) {
			$books = array_values(array_intersect($books, $s['addressbooks']));
		}

		$found = [];                                    // key => [label, count, example]
		$failed = 0;
		foreach ($books as $bookId) {
			try {
				$cards = $this->cardDav->getCards($bookId);
			} catch (\Throwable) {
				$failed++;
				continue;
			}
			foreach ($cards as $card) {
				$labels = LabelMap::labelsInCard((string)$card['carddata']);
				foreach ($labels as $label) {
					$key = LabelMap::key($label);
					if (!isset($found[$key])) {
						$found[$key] = ['label' => $label, 'count' => 0, 'example' => self::cardName((string)$card['carddata'])];
					}
					$found[$key]['count']++;
				}
			}
		}
		foreach (array_keys($s['labels']) as $key) {
			$found[$key] ??= ['label' => (string)$key, 'count' => 0, 'example' => ''];
		}

		$out = [];
		foreach ($found as $key => $f) {
			$map = LabelMap::resolve($f['label'], $s['labels']);
			$out[] = [
				'key' => (string)$key,
				'label' => $f['label'],
				'display' => Defaults::appleLabel($f['label'], $lang),
				'count' => $f['count'],
				'example' => $f['example'],
				'type' => $map['type'],
				'asTitle' => $map['asTitle'],
				'assigned' => $map['assigned'],
				'default' => LabelMap::defaultType($f['label']),
				'suggestion' => LabelMap::suggest($f['label']),
			];
		}
		usort($out, fn (array $a, array $b): int => [$a['assigned'], -$a['count'], $a['key']] <=> [$b['assigned'], -$b['count'], $b['key']]);
		return new JSONResponse(['labels' => $out, 'failedAddressbooks' => $failed]);
	}

	/** FN einer Karte (nur für die Anzeige als Beispiel). */
	private static function cardName(string $cardData): string {
		$text = (string)preg_replace('/\r?\n[ \t]/', '', $cardData);
		return preg_match('/^FN(?:;[^:]*)?:(.*)$/mi', $text, $m) ? trim(strtr($m[1], ['\\,' => ',', '\\;' => ';'])) : '';
	}

	/** Eigene + geteilte Adressbücher, ohne die automatisch erzeugten. */
	private function addressBooks(): array {
		$out = [];
		foreach ($this->cardDav->getAddressBooksForUser('principals/users/' . $this->userId) as $b) {
			if (str_starts_with($b['uri'], 'z-app-generated--') || $b['uri'] === 'z-server-generated--system') {
				continue;   // "Kürzlich kontaktiert", System-Adressbuch
			}
			$owner = $b['{http://owncloud.org/ns}owner-principal'] ?? $b['principaluri'];
			$out[] = [
				'id' => (int)$b['id'],
				'name' => $b['{DAV:}displayname'] ?? $b['uri'],
				'shared' => $owner !== 'principals/users/' . $this->userId,
			];
		}
		return $out;
	}
}
