<?php

namespace OCA\Timesheet\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\L10N\IFactory;
use OCP\Util;
use OCA\Timesheet\Service\AbsenceCommentCatalog;
use OCA\Timesheet\Service\HrService;
use OCA\Timesheet\Service\HrWeeklyMailTemplates;
use OCA\Timesheet\Settings\RuleSettingsForm;
use OCA\Timesheet\Service\MissingEntryReminderMailer;
use OCA\Timesheet\Service\MissingEntryReminderSettings;
use OCA\Timesheet\Db\UserPreferencesStore;
use OCA\Timesheet\Db\TourProgressStore;
use OCA\Timesheet\Db\EmploymentStatusStore;
use OCA\Timesheet\Service\EmploymentStatus;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class PageController extends Controller {

	public function __construct(
		string $appName,
		IRequest $request,
		private HrService $hrService,
		private UserPreferencesStore $userPreferencesStore,
		private IUserSession $userSession,
		private TourProgressStore $tourProgressStore,
		private LoggerInterface $logger,
		private IGroupManager $groupManager,
		private AbsenceCommentCatalog $absenceCommentCatalog,
		private IL10N $l10n,
		private EmploymentStatusStore $employmentStatusStore,
		private RuleSettingsForm $ruleSettingsForm,
		private IFactory $l10nFactory,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		$currentUser = $this->userSession->getUser();
		$isHr = $this->hrService->isHr();
		$isEmployeeAccount = $currentUser !== null && !$isHr && !$this->groupManager->isAdmin($currentUser->getUID());
		// The introduction and personal classification controls belong to ordinary employees.
		$tourEnabled = $isEmployeeAccount;
		$updateNotesEnabled = $currentUser !== null;
		Util::addTranslations('timesheet');

		// Load modules in dependency order.
		Util::addScript('timesheet', 'timesheet-header');
		// Nextcloud keys its browser cache by asset URL and installed app version.
		Util::addScript('timesheet', 'timesheet-runtime-v2');
		Util::addScript('timesheet', 'timesheet-mail-help-v2');
		Util::addScript('timesheet', 'timesheet-entries-v2');
		Util::addScript('timesheet', 'timesheet-employment-status');
		Util::addScript('timesheet', 'timesheet-hr-dashboard-v11');
		Util::addScript('timesheet', 'timesheet-export');
		Util::addScript('timesheet', 'timesheet-copy');
		Util::addScript('timesheet', 'timesheet-settings-v4');
		if ($isHr) {
			Util::addScript('timesheet', 'timesheet-history');
			Util::addScript('timesheet', 'timesheet-rule-settings-v7');
		}
		if ($updateNotesEnabled) {
			Util::addScript('timesheet', 'timesheet-update-notes');
		}
		if ($tourEnabled) {
			Util::addScript('timesheet', 'timesheet-tour-launcher');
			Util::addScript('timesheet', 'timesheet-guided-tour-v6');
		}
		Util::addScript('timesheet', 'timesheet-main-v2');

		Util::addStyle('timesheet', 'timesheet-layout-v12');
		if ($isHr) {
			Util::addStyle('timesheet', 'timesheet-history-v5');
			Util::addStyle('timesheet', 'timesheet-hr-settings-v13');
		}
		if ($updateNotesEnabled) {
			Util::addStyle('timesheet', 'timesheet-release-notes');
		}
		Util::addStyle('timesheet', 'timesheet-help-panels-v3');
		if ($tourEnabled) {
			Util::addStyle('timesheet', 'timesheet-tour');
		}

		$breakPreference = $currentUser
			? $this->userPreferencesStore->getBreakInputPreference($currentUser->getUID())
			: ['breakInputMode' => 'minutes', 'revision' => hash('sha256', '')];
		$historyPreference = ['historyView' => 'cards', 'revision' => hash('sha256', '')];
		$hrOverviewWidthPreference = ['width' => null, 'revision' => ''];
		$historyPreferenceAvailable = false;
		if ($isHr && $currentUser !== null) {
			try {
				$historyPreference = $this->userPreferencesStore->getHistoryViewPreference($currentUser->getUID());
				$historyPreferenceAvailable = true;
			} catch (\Throwable $loadError) {
				// Display preferences must not block access to the employee history.
				$this->logger->warning('Change history view could not be loaded.', ['exception' => $loadError]);
			}
		}
		if ($currentUser !== null) {
			try {
				$hrOverviewWidthPreference = $this->userPreferencesStore->getHrOverviewWidthPreference($currentUser->getUID());
			} catch (\Throwable $loadError) {
				$this->logger->warning('Timesheet view width could not be loaded.', ['exception' => $loadError]);
			}
		}
		$employmentStatus = (new EmploymentStatus())->toPublicArray();
		$employmentStatusAvailable = false;
		if ($currentUser !== null) {
			try {
				$employmentStatus = $this->employmentStatusStore->getStatus($currentUser->getUID())->toPublicArray();
				$employmentStatusAvailable = true;
			} catch (\Throwable $loadError) {
				// A failed classification read disables its controls without blocking recorded times.
				$this->logger->warning('Employment status could not be loaded.', ['exception' => $loadError]);
			}
		}
		$tourProgress = [
			'version' => TourProgressStore::VERSION,
			'employeeCompleted' => false,
			'employeeReminderDismissed' => false,
		];
		$tourStateAvailable = false;
		if ($tourEnabled) {
			try {
				$tourProgress = $this->tourProgressStore->getProgress($currentUser->getUID());
				$tourStateAvailable = true;
			} catch (\Throwable $loadError) {
				// A missing introduction preference must not prevent normal timesheet use.
				$this->logger->warning('Timesheet tour progress could not be loaded.', ['exception' => $loadError]);
			}
		}
		$notificationRuleSettings = null;
		$weeklyMailEditor = null;
		if ($isHr && $currentUser !== null) {
			// Match background delivery even when the editor request overrides its display language.
			$mailLanguage = $this->l10nFactory->getLanguageIterator($currentUser)->current();
			$mailTranslator = $this->l10nFactory->get($this->appName, $mailLanguage);
			$weeklyMailEditor = HrWeeklyMailTemplates::editor($mailTranslator, $mailLanguage);
			$weeklyMailEditor['languages'] = array_values($this->notificationMailLanguages($mailLanguage));
			try {
				$notificationRuleSettings = $this->ruleSettingsForm->getData('notifications');
				$notificationRuleSettings['reminderMailEditor'] = [
					'language' => $mailLanguage,
					'originals' => $this->reminderMailOriginals($mailTranslator),
					'maxLength' => MissingEntryReminderSettings::MAIL_TEMPLATE_MAX_LENGTH,
				];
			} catch (\Throwable $loadError) {
				// A failed rule snapshot must not block entries or personal HR settings.
				$this->logger->warning('Notification rules could not be loaded.', ['exception' => $loadError]);
			}
		}
		return new TemplateResponse($this->appName, 'main', [
			'isHR' => $isHr,
			'notificationRuleSettings' => $notificationRuleSettings,
			'weeklyMailEditor' => $weeklyMailEditor,
			'updateNotesEnabled' => $updateNotesEnabled,
			'breakInputMode' => $breakPreference['breakInputMode'],
			'breakInputRevision' => $breakPreference['revision'],
			'hrOverviewWidthPreference' => $hrOverviewWidthPreference,
			'historyView' => $historyPreference['historyView'],
			'historyViewRevision' => $historyPreference['revision'],
			'historyViewAvailable' => $historyPreferenceAvailable,
			'employmentStatus' => $employmentStatus,
			'employmentStatusAvailable' => $employmentStatusAvailable,
			'canSetFreelancerMode' => $isEmployeeAccount,
			'absenceCommentTerms' => $this->absenceCommentCatalog->getTerms($this->l10n->getLanguageCode()),
			'tourProgress' => $tourProgress,
			'tourEnabled' => $tourEnabled,
			'tourStateAvailable' => $tourStateAvailable,
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getNotificationMailOriginals(mixed $language = null): DataResponse {
		$currentUser = $this->userSession->getUser();
		if ($currentUser === null || !$this->hrService->isHr()) {
			return new DataResponse(['error' => 'Forbidden'], 403);
		}

		$currentLanguage = $this->l10nFactory->getLanguageIterator($currentUser)->current();
		if (!is_string($language) || !isset($this->notificationMailLanguages($currentLanguage)[$language])) {
			return new DataResponse(['error' => 'Invalid notification mail language'], 400);
		}

		// An untranslated account language uses the instance fallback rather than the editor's language.
		$translationLanguage = $this->l10nFactory->languageExists($this->appName, $language)
			? $language
			: $this->l10nFactory->findGenericLanguage($this->appName);
		$translator = $this->l10nFactory->get($this->appName, $translationLanguage);
		return new DataResponse([
			'weekly' => HrWeeklyMailTemplates::editor($translator, $language)['originals'],
			'reminder' => $this->reminderMailOriginals($translator),
		], 200);
	}

	/** @return array<string, array{code: string, name: string}> */
	private function notificationMailLanguages(string $currentLanguage): array {
		$groups = $this->l10nFactory->getLanguages();
		$languages = array_column([...$groups['commonLanguages'], ...$groups['otherLanguages']], null, 'code');
		$languages[$currentLanguage] ??= ['code' => $currentLanguage, 'name' => $currentLanguage];
		return $languages;
	}

	/** @return array{employee: string, hr: string} */
	private function reminderMailOriginals(IL10N $translator): array {
		return [
			'employee' => MissingEntryReminderMailer::originalBody($translator, false),
			'hr' => MissingEntryReminderMailer::originalBody($translator, true),
		];
	}
}
