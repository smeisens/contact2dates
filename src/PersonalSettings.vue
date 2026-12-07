<!--
  Einstellungsseite.
  UI-Bausteine VORHANDEN: @nextcloud/vue, @nextcloud/axios, @nextcloud/router,
  @nextcloud/dialogs, @nextcloud/l10n (Übersetzungen aus l10n/<sprache>.js).

  0.4.0: Übersicht der iPhone-Etiketten mit Zuordnung zu einer Datumsart.
  0.3.0: pro Datumsart Modus (wiederkehrend / Einzeltermine mit Alter) und
  Titelvorlage mit Platzhalter-Knöpfen, Live-Vorschau und Prüfung; alle Texte
  übersetzbar (Englisch als Basis).
-->
<template>
	<NcSettingsSection :name="t('contact_to_dates', 'Birthdays & Anniversaries')"
		:description="t('contact_to_dates', 'Choose which address books and kinds of dates go into the calendar “Birthdays & Anniversaries”. The built-in birthday calendar is turned off for you while this is active.')">
		<NcLoadingIcon v-if="state === 'loading'" :size="32" />

		<NcNoteCard v-else-if="state === 'error'" type="error">
			{{ loadError }}
			<NcButton @click="load">{{ t('contact_to_dates', 'Reload') }}</NcButton>
		</NcNoteCard>

		<template v-else>
			<NcCheckboxRadioSwitch v-model="s.enabled" type="switch">
				{{ t('contact_to_dates', 'Enable') }}
			</NcCheckboxRadioSwitch>

			<fieldset :disabled="!s.enabled" class="contact_to_dates">
				<h3>{{ t('contact_to_dates', 'Address books') }}</h3>
				<p v-if="addressbooks.length === 0">{{ t('contact_to_dates', 'No address books found.') }}</p>
				<NcCheckboxRadioSwitch v-for="ab in addressbooks"
					:key="ab.id"
					v-model="s.addressbooks"
					:value="ab.id">
					{{ ab.name }}<span v-if="ab.shared"> ({{ t('contact_to_dates', 'shared') }})</span>
				</NcCheckboxRadioSwitch>

				<h3>{{ t('contact_to_dates', 'Kinds of dates') }}</h3>
				<p class="contact_to_dates__hint">
					{{ t('contact_to_dates', 'Text in [square brackets] is left out when a value inside it is empty, e.g. the age of a contact without a known year.') }}
					{{ t('contact_to_dates', '“Label” is the name of the kind of date in your language, or the label set on the iPhone.') }}
					{{ t('contact_to_dates', '{customlabel} is only the label you set yourself on the iPhone and empty otherwise, e.g. {customlabel|firstname} for the birthday of a child entered on the parent’s contact with the child’s name as label.') }}
				</p>

				<div v-for="type in typeOrder" :key="type" class="contact_to_dates__type">
					<NcCheckboxRadioSwitch v-model="s.types[type].enabled" type="switch">
						<strong>{{ typeLabels[type] }}</strong>
					</NcCheckboxRadioSwitch>

					<div v-if="s.types[type].enabled" class="contact_to_dates__type-body">
						<div class="contact_to_dates__modes">
							<NcCheckboxRadioSwitch v-model="s.types[type].mode" type="radio" value="recurring" :name="'mode-' + type">
								{{ t('contact_to_dates', 'One recurring event') }}
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-model="s.types[type].mode" type="radio" value="yearly" :name="'mode-' + type">
								{{ t('contact_to_dates', 'Separate events per year (with age)') }}
							</NcCheckboxRadioSwitch>
						</div>

						<div :ref="el => inputs[type] = el">
							<NcTextField v-model="s.types[type].template"
								:label="t('contact_to_dates', 'Title')"
								:error="!!previews[type]?.error"
								:helper-text="previews[type]?.error ?? ''"
								maxlength="200" />
						</div>
						<div class="contact_to_dates__chips">
							<NcButton v-for="tok in tokensFor(type)"
								:key="tok.token"
								size="small"
								variant="tertiary"
								@click="insertToken(type, tok.token)">
								+ {{ tok.label }}
							</NcButton>
							<NcButton size="small" variant="tertiary" @click="s.types[type].template = defaultTemplates[type]">
								↺ {{ t('contact_to_dates', 'Default') }}
							</NcButton>
						</div>
						<p v-if="previews[type] && !previews[type].error" class="contact_to_dates__preview">
							{{ t('contact_to_dates', 'Preview') }}:
							<strong>{{ s.types[type].mode === 'yearly' ? previews[type].yearly : previews[type].recurring }}</strong>
						</p>
					</div>
				</div>

				<h3>{{ t('contact_to_dates', 'Labels from the iPhone') }}</h3>
				<p class="contact_to_dates__hint">
					{{ t('contact_to_dates', 'Dates entered on the iPhone carry a label. Assign each label to a kind of date. If a contact has two dates of the same kind on the same day (e.g. entered on the iPhone and in Nextcloud), only one event is created.') }}
				</p>
				<NcLoadingIcon v-if="labelsState === 'loading'" :size="24" />
				<NcNoteCard v-else-if="labelsState === 'error'" type="error">
					{{ t('contact_to_dates', 'Labels could not be loaded.') }}
					<NcButton @click="loadLabels">{{ t('contact_to_dates', 'Reload') }}</NcButton>
				</NcNoteCard>
				<template v-else-if="labelsState === 'ready'">
					<p v-if="labels.length === 0">{{ t('contact_to_dates', 'No labels found in the selected address books.') }}</p>
					<table v-else class="contact_to_dates__labels">
						<thead>
							<tr>
								<th>{{ t('contact_to_dates', 'Label') }}</th>
								<th>{{ t('contact_to_dates', 'Contacts') }}</th>
								<th>{{ t('contact_to_dates', 'Kind of date') }}</th>
								<th>{{ t('contact_to_dates', 'Label as title') }}</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="row in labels" :key="row.key">
								<td>
									<strong>{{ row.display }}</strong>
									<span v-if="!isAssigned(row)" class="contact_to_dates__badge">{{ t('contact_to_dates', 'new') }}</span>
								</td>
								<td class="contact_to_dates__muted">
									{{ row.count }}<span v-if="row.example"> · {{ row.example }}</span>
								</td>
								<td>
									<select :value="labelType(row)"
										:aria-label="t('contact_to_dates', 'Kind of date for {label}', { label: row.display })"
										@change="setLabel(row, { type: $event.target.value })">
										<option v-for="tp in labelTargets" :key="tp" :value="tp">
											{{ tp === 'ignore' ? t('contact_to_dates', 'Ignore') : typeLabels[tp] }}{{ tp === row.default ? ' (' + t('contact_to_dates', 'default') + ')' : '' }}
										</option>
									</select>
									<NcButton v-if="row.suggestion && !isAssigned(row) && row.suggestion !== labelType(row)"
										size="small"
										variant="tertiary"
										@click="setLabel(row, { type: row.suggestion })">
										{{ t('contact_to_dates', 'Suggestion: {type}', { type: typeLabels[row.suggestion] }) }}
									</NcButton>
									<p v-if="labelType(row) !== 'ignore' && !s.types[labelType(row)]?.enabled" class="contact_to_dates__warning">
										{{ t('contact_to_dates', 'This kind of date is switched off above.') }}
									</p>
								</td>
								<td>
									<NcCheckboxRadioSwitch :model-value="labelAsTitle(row)"
										:disabled="labelType(row) === 'ignore'"
										@update:model-value="v => setLabel(row, { asTitle: v })">
										<span class="hidden-visually">{{ t('contact_to_dates', 'Label as title') }}</span>
									</NcCheckboxRadioSwitch>
									<NcButton v-if="s.labels[row.key]"
										size="small"
										variant="tertiary"
										:aria-label="t('contact_to_dates', 'Reset assignment')"
										:title="t('contact_to_dates', 'Reset assignment')"
										@click="resetLabel(row)">
										↺
									</NcButton>
								</td>
							</tr>
						</tbody>
					</table>
					<p class="contact_to_dates__hint">
						{{ t('contact_to_dates', '“Label as title”: the event is called exactly like the label, e.g. “✝ Hannes”, without the title template.') }}
					</p>
					<NcCheckboxRadioSwitch v-model="s.mergeExactDates" type="switch">
						{{ t('contact_to_dates', 'Merge “Other dates” with a date from Nextcloud on exactly the same day (day, month and year)') }}
					</NcCheckboxRadioSwitch>
					<p class="contact_to_dates__hint">
						{{ t('contact_to_dates', 'Example: a date of death entered in Nextcloud and the same date with the iPhone label “Other” give one event “date of death”.') }}
					</p>
					<NcButton size="small" @click="loadLabels">
						{{ t('contact_to_dates', 'Search labels again') }}
					</NcButton>
					<NcNoteCard v-if="labelsFailed > 0" type="warning">
						{{ n('contact_to_dates', '%n address book could not be read', '%n address books could not be read', labelsFailed) }}
					</NcNoteCard>
				</template>

				<template v-if="anyYearly">
					<h3>{{ t('contact_to_dates', 'Separate events') }}</h3>
					<NcSelect v-model="yearsAhead"
						:options="yearsOptions"
						label="label"
						:input-label="t('contact_to_dates', 'Create events for')"
						:clearable="false" />
				</template>

				<h3>{{ t('contact_to_dates', 'Reminder') }}</h3>
				<NcSelect v-model="reminder"
					:options="reminderOptions"
					label="label"
					:input-label="t('contact_to_dates', 'Reminder')"
					:clearable="false" />
			</fieldset>

			<NcNoteCard type="info">
				{{ t('contact_to_dates', 'You can add your own events to this calendar; they are kept. Changes to generated events are overwritten at the next synchronisation.') }}
				{{ t('contact_to_dates', 'While the app is enabled, the calendar is restored if it is deleted in the Calendar app. To remove it, turn the app off here.') }}
			</NcNoteCard>

			<h3>{{ t('contact_to_dates', 'Status') }}</h3>
			<p class="contact_to_dates__status">
				{{ statusText }}
				<span v-if="saving"> · {{ t('contact_to_dates', 'saving …') }}</span>
			</p>
		</template>
	</NcSettingsSection>
</template>

<script setup>
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t, n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'

const url = generateUrl('/apps/contact_to_dates/settings')
const previewUrl = generateUrl('/apps/contact_to_dates/preview')
const state = ref('loading')          // loading | error | ready
const loadError = ref('')
const s = ref({})
const status = ref({})
const addressbooks = ref([])
const defaultTemplates = ref({})
const saving = ref(false)
const previews = reactive({})         // type → {recurring, yearly} | {error}
const inputs = {}                     // type → Wrapper-Element des Textfelds
let pending = false
let timer = null
const previewTimers = {}
// 0.5.2: Reihenfolge der Antworten absichern. Jede Vorschau-Anfrage bekommt eine
// laufende Nummer; eine ältere Antwort, die nach einer neueren eintrifft, wird verworfen.
const previewSeq = {}                 // type → Nummer der letzten gesendeten Anfrage
const previewPending = {}             // type → true, solange die Vorschau zur aktuellen Vorlage fehlt
let saveBlocked = false               // Speichern wartete auf Vorschau oder hatte einen Vorlagenfehler
let labelsSeq = 0
let labelsBooks = null                // Adressbücher, für die die Etiketten zuletzt geladen wurden
let stopWatch = null

const typeOrder = ['BDAY', 'ANNIVERSARY', 'DEATHDATE', 'X-ABDATE']
const typeLabels = {
	BDAY: '🎂 ' + t('contact_to_dates', 'Birthdays'),
	ANNIVERSARY: '💍 ' + t('contact_to_dates', 'Anniversaries'),
	DEATHDATE: t('contact_to_dates', 'Dates of death'),
	'X-ABDATE': '📅 ' + t('contact_to_dates', 'Other dates (iPhone)'),
}
const baseTokens = [
	{ token: '{name}', label: t('contact_to_dates', 'Full name') },
	{ token: '{nickname|firstname}', label: t('contact_to_dates', 'Nickname or first name') },
	{ token: '{firstname}', label: t('contact_to_dates', 'First name') },
	{ token: '{lastname}', label: t('contact_to_dates', 'Last name') },
	{ token: '{year}', label: t('contact_to_dates', 'Year') },
	{ token: '{age}', label: t('contact_to_dates', 'Age / years') },
	{ token: '{ordinal}', label: t('contact_to_dates', 'Ordinal (e.g. 22nd)') },
	{ token: '{label}', label: t('contact_to_dates', 'Label') },
	{ token: '{customlabel|firstname}', label: t('contact_to_dates', 'iPhone label or first name') },
]
// 0.3.2: {label} für alle Datumsarten (Geburtstag, Jahrestag, Todestag, iPhone-Bezeichnung)
function tokensFor() {
	return baseTokens
}

// ─── 0.4.0 Etiketten vom iPhone ─────────────────────────────────────────
const labelsUrl = generateUrl('/apps/contact_to_dates/labels')
const labels = ref([])
const labelsState = ref('idle')       // idle | loading | error | ready
const labelsFailed = ref(0)
const labelTargets = [...typeOrder, 'ignore']

async function loadLabels() {
	const seq = ++labelsSeq
	labelsState.value = 'loading'
	labelsBooks = booksKey()
	try {
		const { data } = await axios.get(labelsUrl)
		if (seq !== labelsSeq) {
			return                        // inzwischen neu angefordert
		}
		labels.value = data.labels ?? []
		labelsFailed.value = data.failedAddressbooks ?? 0
		labelsState.value = 'ready'
	} catch (e) {
		if (seq === labelsSeq) {
			labelsState.value = 'error'
		}
	}
}
const booksKey = () => [...(s.value.addressbooks ?? [])].sort((a, b) => a - b).join(',')
const labelEntry = (row) => s.value.labels?.[row.key]
const isAssigned = (row) => !!labelEntry(row)
const labelType = (row) => labelEntry(row)?.type ?? row.default
const labelAsTitle = (row) => labelEntry(row)?.asTitle ?? false
function setLabel(row, patch) {
	const current = { type: labelType(row), asTitle: labelAsTitle(row) }
	// neues Objekt zuweisen, damit der Watcher sicher auslöst
	s.value.labels = { ...s.value.labels, [row.key]: { ...current, ...patch } }
}
function resetLabel(row) {
	const copy = { ...s.value.labels }
	delete copy[row.key]
	s.value.labels = copy
}
// Neu gewählte Adressbücher → Etiketten neu einlesen, sobald gespeichert ist (siehe save())

const reminderOptions = [
	{ value: null, label: t('contact_to_dates', 'None') },
	{ value: 'PT9H', label: t('contact_to_dates', 'On the day, 9:00') },
	{ value: '-PT15H', label: t('contact_to_dates', 'The day before, 9:00') },
	{ value: '-P6DT15H', label: t('contact_to_dates', 'One week before, 9:00') },
]
const reminder = computed({
	get: () => reminderOptions.find(o => o.value === s.value.reminder) ?? reminderOptions[0],
	set: (o) => { s.value.reminder = o.value },
})
const yearsOptions = [1, 2, 3, 4, 5].map(y => ({
	value: y,
	label: y === 1
		? t('contact_to_dates', 'this year only')
		: n('contact_to_dates', 'this year and the next year', 'this year and the next %n years', y - 1),
}))
const yearsAhead = computed({
	get: () => yearsOptions.find(o => o.value === s.value.yearsAhead) ?? yearsOptions[1],
	set: (o) => { s.value.yearsAhead = o.value },
})
const anyYearly = computed(() => typeOrder.some(tp => s.value.types?.[tp]?.enabled && s.value.types[tp].mode === 'yearly'))

const fmt = (ts) => ts ? new Date(ts * 1000).toLocaleString() : '–'
const statusText = computed(() => {
	const st = status.value
	switch (st.state) {
	case 'ok':
		return t('contact_to_dates', 'Last synchronised: {time} · {events} events from {contacts} contacts · no errors',
			{ time: fmt(st.lastSuccess), events: st.events, contacts: st.contactsOk })
	case 'partial': {
		const parts = [t('contact_to_dates', 'Last attempt: {time}', { time: fmt(st.lastAttempt) })]
		if (st.contactsFailed > 0) {
			parts.push(n('contact_to_dates', '%n contact could not be processed – its existing events are kept',
				'%n contacts could not be processed – their existing events are kept', st.contactsFailed))
		}
		if (st.writeFailures > 0) {
			parts.push(n('contact_to_dates', '%n calendar change failed – will be retried',
				'%n calendar changes failed – will be retried', st.writeFailures))
		}
		if (st.lastError) {
			parts.push(t('contact_to_dates', 'Error: {error}', { error: st.lastError }))
		}
		if (st.lastSuccess) {
			parts.push(t('contact_to_dates', 'last without errors: {time}', { time: fmt(st.lastSuccess) }))
		}
		return parts.join(' · ')
	}
	case 'disabled':
		return st.calendarKept
			? t('contact_to_dates', 'Disabled · The calendar was kept because it contains events you added yourself. You can delete it in the Calendar app.')
			: t('contact_to_dates', 'Disabled')
	default:
		return s.value.enabled
			? t('contact_to_dates', 'Synchronisation is scheduled (runs with the next background job)')
			: t('contact_to_dates', 'Never synchronised')
	}
})

function messageFor(e, fallback) {
	if (e?.response?.status === 401) {
		return t('contact_to_dates', 'Session expired – please reload the page.')
	}
	return e?.response?.data?.message ?? fallback
}

// ─── Laden / Speichern ──────────────────────────────────────────────────
async function load() {
	state.value = 'loading'
	stopWatch?.()
	try {
		const { data } = await axios.get(url)
		s.value = data.settings
		// PHP liefert eine leere Zuordnung als [] → als Objekt führen, sonst gehen Schlüssel beim Senden verloren
		if (!s.value.labels || Array.isArray(s.value.labels)) {
			s.value.labels = {}
		}
		status.value = data.status ?? {}
		addressbooks.value = data.addressbooks
		defaultTemplates.value = data.defaultTemplates ?? {}
		state.value = 'ready'
		typeOrder.forEach(tp => schedulePreview(tp, 0))
		// erst NACH dem Laden beobachten, sonst würde das Laden selbst speichern
		stopWatch = watch(s, scheduleSave, { deep: true })
		loadLabels()
	} catch (e) {
		loadError.value = messageFor(e, t('contact_to_dates', 'Settings could not be loaded.'))
		state.value = 'error'
	}
}

function scheduleSave() {
	clearTimeout(timer)
	timer = setTimeout(save, 800)
}

async function save() {
	timer = null
	// 0.5.2: Vorschau zur aktuellen Vorlage noch unterwegs oder Vorlage ungültig →
	// jetzt nicht speichern, aber vormerken. Sobald alle Vorschauen ohne Fehler da
	// sind, wird das Speichern nachgeholt (siehe schedulePreview).
	if (typeOrder.some(tp => previewPending[tp] || previews[tp]?.error)) {
		saveBlocked = true
		return
	}
	saveBlocked = false
	if (saving.value) {
		pending = true
		return
	}
	saving.value = true
	try {
		const { data } = await axios.put(url, { settings: s.value })
		status.value = data.status ?? status.value
		showSuccess(t('contact_to_dates', 'Saved – the calendar will be updated with the next background job'))
		if (labelsBooks !== null && labelsBooks !== booksKey()) {
			loadLabels()                  // andere Adressbücher gespeichert → Etiketten neu einlesen
		}
	} catch (e) {
		showError(messageFor(e, t('contact_to_dates', 'Saving failed')))
	} finally {
		saving.value = false
		if (pending) {
			pending = false
			save()
		}
	}
}

// ─── Vorschau / Platzhalter ─────────────────────────────────────────────
function schedulePreview(type, delay = 400) {
	clearTimeout(previewTimers[type])
	previewPending[type] = true
	previewTimers[type] = setTimeout(async () => {
		const seq = previewSeq[type] = (previewSeq[type] ?? 0) + 1
		let result
		try {
			const { data } = await axios.post(previewUrl, { template: s.value.types[type].template, type })
			result = data
		} catch (e) {
			result = { error: messageFor(e, t('contact_to_dates', 'Invalid title')) }
		}
		if (seq !== previewSeq[type]) {
			return                        // veraltete Antwort, eine neuere ist unterwegs oder schon da
		}
		previews[type] = result
		previewPending[type] = false
		if (saveBlocked && !typeOrder.some(tp => previewPending[tp] || previews[tp]?.error)) {
			scheduleSave()                // zurückgehaltenes Speichern nachholen
		}
	}, delay)
}
watch(() => typeOrder.map(tp => s.value.types?.[tp]?.template), (now, before) => {
	typeOrder.forEach((tp, i) => {
		if (before && now[i] !== before[i]) {
			schedulePreview(tp)
		}
	})
})

async function insertToken(type, token) {
	const input = inputs[type]?.querySelector('input')
	const tpl = s.value.types[type].template ?? ''
	const pos = input?.selectionStart ?? tpl.length
	s.value.types[type].template = tpl.slice(0, pos) + token + tpl.slice(input?.selectionEnd ?? pos)
	await nextTick()
	input?.focus()
	input?.setSelectionRange(pos + token.length, pos + token.length)
}

onMounted(load)
onUnmounted(() => {
	stopWatch?.()
	Object.values(previewTimers).forEach(clearTimeout)
	if (timer !== null) {
		clearTimeout(timer)
		timer = null
		save()                        // offene Änderung beim Verlassen sofort senden
	}
})
</script>

<style scoped>
.contact_to_dates__type {
	margin-block: 12px;
	padding-block: 8px;
	border-top: 1px solid var(--color-border);
}
.contact_to_dates__type-body {
	padding-inline-start: 32px;
	max-width: 640px;
}
.contact_to_dates__modes {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 24px;
	margin-block-end: 8px;
}
.contact_to_dates__chips {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin-block: 4px;
}
.contact_to_dates__labels {
	border-collapse: collapse;
	margin-block: 8px;
}
.contact_to_dates__labels th,
.contact_to_dates__labels td {
	padding: 4px 12px 4px 0;
	text-align: start;
	vertical-align: top;
}
.contact_to_dates__labels td {
	border-top: 1px solid var(--color-border);
}
.contact_to_dates__labels select {
	min-width: 220px;
}
.contact_to_dates__badge {
	margin-inline-start: 6px;
	padding: 0 6px;
	border-radius: var(--border-radius-pill, 12px);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-size: 0.85em;
}
.contact_to_dates__warning {
	color: var(--color-warning-text, var(--color-warning));
	margin: 2px 0 0;
}
.contact_to_dates__hint,
.contact_to_dates__muted,
.contact_to_dates__preview {
	color: var(--color-text-maxcontrast);
}
</style>
