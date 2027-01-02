/**
 * A stand-in for the ./core a page opened before the shared web UI builders moved into it.
 *
 * The browser keeps the first ./core a page loads for as long as the page stays open, and the
 * administrator shell is loaded later, so a page opened before an update runs the newer shell
 * against its older core (see newerCoreFunction in admin-web-app.mjs). That core had everything
 * the current one has except these builders, which the shell then draws with its own copies.
 */
import { readFile } from 'node:fs/promises';

/** What ./core gained when the shared web UI builders moved into it, what draws the Overview and More since, the drafts of the schedules, the groups that take turns, the request to look at the family's emergency info, and the weekends with a livestream. */
export const SHARED_UI_BUILDER_EXPORTS = Object.freeze([
	'AWAY_CLASH_ALREADY_NOTIFIED_TEXT',
	'AWAY_CLASH_ASK',
	'AWAY_CLASH_BODY',
	'AWAY_CLASH_CANT_DO_LABEL',
	'AWAY_CLASH_HOSPITALITY_TEXT',
	'AWAY_CLASH_TITLE',
	'AWAY_CLASH_TOO_SOON_TEXT',
	'AWAY_DATES_INTRO_TEXT',
	'AWAY_DATES_SAVED_TEXT',
	'COMING_UP_FIRST',
	'DRAFT_BADGE',
	'FIELD_SERVICE_GROUP_TURNS_WORDING',
	'FILTER_STATUS_DEBOUNCE_MS',
	'NOT_PUBLISHED_YET',
	'SCHEDULE_DRAFT_ARCHIVED_TEXT',
	'SCHEDULE_DRAFT_KINDS',
	'SCHEDULE_DRAFT_NAMES',
	'SCHEDULE_PUBLISH_UNCERTAIN_TEXT',
	'TOP_NOTICES',
	'awayClashesAfterChange',
	'awayClashesAfterNotice',
	'awayDatesAddForm',
	'awayDatesClashWarning',
	'awayDatesPeriodList',
	'awayDaysLabel',
	'classifySchedulePublishFailure',
	'createFilterStatusRegion',
	'createNoticePreviews',
	'createNoticeProposalsView',
	'createNotificationOfferController',
	'daysAwayText',
	'emergencyInfoRequestAnswered',
	'emergencyInfoRequestCard',
	'fieldServiceDateGroup',
	'fieldServiceFirstGroupTurn',
	'fieldServiceGroupTurnsFrom',
	'fieldServiceGroupTurnsText',
	'fieldServiceMeetingByKey',
	'fieldServiceSkipHint',
	'fieldServiceTurnRequest',
	'fieldServiceTurnState',
	'formFieldset',
	'formatOfflineFollowUpText',
	'isNoticeOpened',
	'matchBrowserBar',
	'monthlyReportPromptText',
	'monthlyReportRow',
	'moreMenuGroups',
	'noticeBoardRights',
	'noticeFileLabels',
	'noticeFileView',
	'noticeFingerprint',
	'noticeProposalRequests',
	'notificationsSettingsCard',
	'openedNoticesNow',
	'overviewComingUp',
	'overviewDateLine',
	'overviewFirstRows',
	'overviewHeaderWithoutPart',
	'overviewHero',
	'overviewIcon',
	'overviewNextPart',
	'overviewPartDetails',
	'overviewPartFlags',
	'overviewRow',
	'overviewRowList',
	'overviewRowText',
	'overviewSavedCopyNote',
	'overviewSection',
	'overviewTopNotices',
	'parseEmergencyInfoConfirmation',
	'parseNoticeProposals',
	'parseScheduleDraftDetail',
	'parseScheduleDrafts',
	'parseTalkDraftRoles',
	'parseTalkLivestream',
	'parseUnpublishedMonths',
	'personalTerritoryCardTitle',
	'personalTerritoryDetailSection',
	'personalTerritoryDueBadge',
	'personalTerritoryMapNodes',
	'personalTerritoryRequestStatusCard',
	'personalTerritoryReturnFlow',
	'personalTerritoryViewState',
	'pioneerLogReportBlock',
	'pioneerMonthText',
	'readOpenedNotices',
	'renderLoadErrorState',
	'sameSelfEmergencyRecord',
	'scheduleDraftNeed',
	'scheduleDraftWords',
	'scheduleMonthLabel',
	'scheduleNotPublished',
	'scheduleNotPublishedMonthText',
	'scheduleNotPublishedText',
	'scheduleOfflineFollowUpGroups',
	'scheduleOwnerMonth',
	'schedulePublishWentThrough',
	'schedulePublishWords',
	'schedulePublishedText',
	'selfEmergencyNotSavedText',
	'shepherdingHouseholdPicker',
	'shepherdingVisitorPicker',
	'shepherdingVisitorText',
	'specialTerritoryTypeLabel',
	'talkRowWithoutLegacyWords',
	'territoryTypeBadge',
	'territoryTypeFilterBar',
	'topNoticeSnippet',
	'topNotices',
	'unpublishedScheduleKinds',
	'unpublishedScheduleMonths',
	'witnessingShiftsStatus',
]);

/** Today's core source with the shared UI builders no longer exported: the older core, as far as the shell can tell. */
export async function coreWithoutSharedUiBuilders() {
	const today = await readFile(new URL('../../assets/participant-web-core-v1.mjs', import.meta.url), 'utf8');
	const left = new Set(SHARED_UI_BUILDER_EXPORTS);
	const older = today.replace(
		/^export ((?:async )?(?:function|const|let|class) ([A-Za-z0-9_$]+))/gm,
		(whole, declaration, name) => {
			if (!left.has(name)) return whole;
			left.delete(name);
			return declaration;
		}
	);
	// A builder renamed or removed since would leave this stand-in proving nothing.
	if (left.size > 0) throw new Error(`./core no longer exports ${[...left].join(', ')}: update SHARED_UI_BUILDER_EXPORTS.`);
	return older;
}
