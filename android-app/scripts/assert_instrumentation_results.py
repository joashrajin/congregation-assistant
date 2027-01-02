#!/usr/bin/env python3
"""Fail CI when Android instrumentation silently skips a security boundary."""

from __future__ import annotations

import argparse
import hashlib
from pathlib import Path
import sys
import time
from typing import Callable
import xml.etree.ElementTree as ET


REQUIRED_SUITE = (
    "za.org.congregationassistant.data.CredentialKeyInstrumentationTest"
)
REQUIRED_TESTS = frozenset(
    {
        "administratorSigningAndSessionEncryptionLockAndRecoverTogether",
        "clearingSessionPreservesSigningPolicyUntilSigningKeyReset",
        "malformedSessionEnvelopesAreErasedInsteadOfPersisting",
        "markerlessParticipantKeysStayForegroundUsableButReminderIneligible",
        "participantSigningAndSessionEncryptionRemainUsableWhileLocked",
        "staleSessionOwnershipCannotClearOrOverwriteAReplacementPairing",
    }
)
API31_EXECUTED_TESTS = {
    "za.org.congregationassistant.AdminNumbersAfterChangeTest": frozenset(
        {
            "aChoiceSavedWhileAnOlderLoadIsUnderWay_staysAsThatLoadEnds",
            "aChoiceWhoseReloadFailsBesideAnOlderLoad_isReadAgainAsThatLoadEnds",
            "aHallWeekSavedWithoutAnAnswer_isNotShownAsItWasAndIsReadAgainAsMoreOpens",
            "anApplicationOfTheirOwn_countsInRequestsAsItIsSentAndTakenBack",
            "attendanceSavedHere_isNoLongerToEnterThoughTheNumbersCouldNotBeReadAgain",
            "changeOverseerFromARequest_opensOnItsOwnScreenOnlyAndGoesBackToRequests",
            "missingReportsOpenedDuringARefresh_showWhatThatRefreshBrings",
            "whatTheLastLoadDidNotGet_isReadAgainOnceAsMoreOpens",
            "whileTheFirstLoadGoesOn_theOverviewIsStillCheckingAndAMonthAskedForIsReadAsItEnds",
        }
    ),
    "za.org.congregationassistant.AppStartLoadingTest": frozenset(
        {
            "administratorStart_aPhoneLinkedToNobodyOpensOnItsOverview",
            "animationsOff_theMarkStandsStillAtOnceAndFollowsTheSettingWhileShowing",
            "attendanceFirst_itsLoadEndingLeavesTheMarkUntilTheAssignmentsArrive",
            "firstAnswers_aLoginEndedBeforeTheRestArrivesLeavesNothingOnTheScreen",
            "firstAnswers_aPrivacyNoticeThatWaitsComesBeforeThem",
            "firstAnswers_nothingIsSaidToBeAssignedUntilTheHallCleaningIsKnown",
            "firstAnswers_theAppOpensWithThemWhileTheRestOfTheLoadIsOnItsWay",
            "firstLoad_showsTheMarkAndLoadingLineUntilTheAssignmentsArrive",
            "firstLoadFailing_aRefreshShowsThePlainLoadingLineNotTheMark",
            "largeText_theMarkAndLineFitASmallScreenInLightAndDarkAndScrollWhenShort",
            "opening_aFastConnectionReadWaitsUntilTheAppIsBuilt",
            "opening_aSlowConnectionReadShowsTheMarkNotThePairingScreen",
            "savedCopy_opensAtOnceWithNoMarkWhileWordPressAnswers",
            "scheduleStart_aPhoneWithoutAnOverviewShowsTheMarkOnTheSchedule",
            "startupGate_theLineStaysPutAndAShownScreenStaysAfterATripAwayAndARecreation",
            "unlocking_theFirstLoadAfterALockedConnectionShowsTheMark",
        }
    ),
    "za.org.congregationassistant.AttendanceAccessChangeTest": frozenset(
        {
            "elderWhoStaysAttendant_losesTheMonthsAndGraphsAndGetsThemBackAsElder",
        }
    ),
    "za.org.congregationassistant.ConnectedStateRestorationTest": frozenset(
        {
            "restoredWeekAndScrollStateAreClearedWhenAnotherDeviceIsPaired",
        }
    ),
    "za.org.congregationassistant.EdgeToEdgeLayoutTest": frozenset(
        {
            "connectedFrame_keepsHeaderNavigationAndScreenClearOfSystemBarsCutoutAndKeyboard",
        }
    ),
    "za.org.congregationassistant.MainActivityReplayTest": frozenset(
        {
            "connectLink_isAnsweredWhenTappedAndNotWhenAnUpdateHandsItBack",
            "connectLink_reviewComesBackAfterAnUpdateOnAPhoneNotYetConnected",
            "notification_opensItsPageWhenTappedAndNotWhenAnUpdateHandsItBack",
        }
    ),
    "za.org.congregationassistant.NoticePreviewsTest": frozenset(
        {
            "anOpenNoticeShowsItsFiles_readOneAtATimeAndOnce_andNoneAfterDisconnecting",
            "thePinnedNoticesFilesComeBackWithTheSavedNotices_andNoneStaysWhileNoCopyIsKept",
            "thePinnedNoticesPicturesAreThereAsSoonAsTheAppOpensAgain_andGoWhenItIsUnpinned",
        }
    ),
    "za.org.congregationassistant.NotificationPermissionTest": frozenset(
        {
            "firstAsk_afterConnectingOnceThenFromSettingsUntilAndroidStopsAskingThenItsSettings",
            "firstAsk_closedWithBackStillLetsSettingsAsk",
            "firstAsk_neverFollowsADialogAskedForDuringTheFirstLoad",
            "firstAsk_refusedTwiceBeforeTheUpdateGetsAOneTimeCard",
            "firstAsk_waitsWhileADialogIsOpenOnTheScreen",
            "newConnection_allowingNotificationsStartsWithTheDayBeforeAndOnTheDay",
            "newConnection_startingRemindersWaitForALoadThatReadsTheAssignments",
        }
    ),
    "za.org.congregationassistant.OwnFamilyEmergencyTest": frozenset(
        {
            "aCorrectionIsSavedAfterAnotherMemberOnlySaidStillUpToDate",
            "aCorrectionIsSavedAfterTheAnswerToTheirOwnStillUpToDateWasLost",
            "aPublisherWhoIsNotThePrimaryContactSeesWhoCanChangeIt",
            "aRecordSomebodyChangedMeanwhileStartsTheFormAgainAndSaysSo",
            "leavingTheOverviewClosesWhatItsCardOpened",
            "theBellAndTheNotificationGoWithTheAnswerAndAnInboxThatFailsDoesNotDisturbIt",
            "theOverviewsCardOpensItThereAndStillUpToDateAnswersTheRequest",
            "thePrimaryContactOpensItFromMoreAndCanEdit",
            "whatWasTypedAfterASaveWhoseAnswerWasLostIsSavedToo",
        }
    ),
    "za.org.congregationassistant.PublicTalkProgrammeOpenTest": frozenset(
        {"openingTheProgrammeAsksTheServerAndTryAgainAsksAgain"}
    ),
    "za.org.congregationassistant.PublicWitnessingTest": frozenset(
        {
            "aBookingShowsOnTheOverviewUntilItIsCancelledAfterAQuestion",
            "aShiftDuringAwayDatesIsBookedOnlyAfterAYes",
            "aShiftFilledMeanwhileSaysSoAndTheListIsReadAgain",
            "largeText_theButtonsAndTheQuestionStayReachable",
            "losingTheApprovalClosesThePageAndSaysWhy",
        }
    ),
    "za.org.congregationassistant.GroupLeaderFieldServiceTest": frozenset(
        {
            "leaderWithAScreenLock_seesSentReportsReadOnlyAndSavesOnlyTheOneHeFilledIn",
            "leaderWithoutAScreenLock_seesTheScreenLockCardAndNoReports",
            "publisherWhoLeadsNoGroup_seesOnlyHisOwnReportAsBefore",
            "reportSentMeanwhile_keepsWhatHeTypedForStillMissingRowsAndSaysSo",
        }
    ),
    "za.org.congregationassistant.InboxNavigationSurfaceTest": frozenset(
        {
            "aTappedNoticeNotificationBringsTheNoticesOfAPhoneThatPostsThemIntoView",
            "notificationDeepLinksAndInboxItemsDismissMoreScreenAndBackFromMoreTabRestoresMore",
            "openingInboxFromPeopleTabHidesPeopleSwitcherAndBottomBarAndRefreshesInbox",
            "openingInboxOfflineHidesSavedCopyBannerButKeepsGlobalOfflineBanner",
        }
    ),
    "za.org.congregationassistant.OverviewOpensScheduleAtAssignmentTest": frozenset(
        {
            "largeText_anAssignmentOnTheOverviewOpensTheScheduleAtItHighlighted",
            "rotation_keepsARequestWhileTheScheduleLoadsAndPlacesAShownPartAgain",
        }
    ),
    "za.org.congregationassistant.notifications.ParticipantNotificationPreferencesTest":
        frozenset(
            {
                "blockedDeliveryInvalidatesEachGenerationOnlyOnce",
                "damagedBindingCannotTransferOptInToAnotherParticipant",
                "disablingHalfOfCombinedReminderRequiresStandaloneReplacement",
                "eachSettingsChangeAdvancesWorkOwnershipGeneration",
                "legacyCombinedDeliveryRequiresRepresentationMigration",
                "legacyTwoOptionPreferencesPreserveChoicesAndDefaultLeadTimesOff",
                "missingOverviewPreservesLeadAnchorsAndEvaluationCursor",
                "permissionResetClearsOnlyDeliveryState",
                "recordedIndependentDeliveryPersistsRepresentationMigration",
                "reminderDefaultsDueStaysWithItsConnection",
                "workOwnershipGenerationSurvivesParticipantReplacement",
            }
        ),
    "za.org.congregationassistant.notifications.ParticipantNotificationOwnerTest":
        frozenset(
            {
                "missingOverviewPreservesExactLeadStateAndVisibleSlot",
                "currentSignedWorkerPersistsPhoneAndBoundarySuccessors",
                "concurrentWorkers_anOlderAnswerThatArrivesLastIsDropped",
                "lockedAdministratorRemindersWaitForUnlockThenDeliver",
                "outOfScopeCoordinatorClearsReminderOwnership",
                "persistedLeadChoiceCanTurnOffAndBackOnBeforeInitialFetch",
                "staleSignedOverviewRetriesBeforeMutatingDeliveryState",
                "successfulLegacyResponsePersistsUnsupportedCapabilityAcrossRecreation",
                "successfulSignedResponsePersistsSupportedCapabilityAcrossRecreation",
                "verifiedBoundaryEnqueuesIndependentDurableWork",
            }
        ),
    "za.org.congregationassistant.notifications.ParticipantNotificationPublisherPolicyTest":
        frozenset(
            {
                "fourReminderKindsBuildUniqueSecretCountOnlyNotificationsAndCleanupStates",
            }
        ),
    "za.org.congregationassistant.data.OfflineTerritoryMapKeystoreTest": frozenset(
        {
            "savedMapsAreKeystoreEncryptedAndRemovingThemDeletesTheKey",
        }
    ),
    "za.org.congregationassistant.data.OfflineSnapshotKeystoreTest": frozenset(
        {
            "theSavedCopyIsKeptAndReadBackWithOrWithoutAScreenLock",
            "aScreenLockAddedOrRemovedErasesTheCopyAndMakesAKeyWithTheRightRule",
        }
    ),
    "za.org.congregationassistant.ui.NoticePreviewDrawingTest": frozenset(
        {
            "aPdfShowsItsFirstPageOnWhite",
            "aPhotoIsDrawnTheRightWayUp",
            "aPictureIsDrawnAsLargeAsAPhoneNeeds",
            "whatCannotBeDrawnIsLeftOut",
        }
    ),
    "za.org.congregationassistant.ui.screens.AccessibilityLayoutTest": frozenset(
        {
            "administratorOverview_aNoticeIsAboveWhatWaits",
            "administratorOverview_largeTextOpenPartsHaveAButtonOnlyWhereSomeoneCanBeChosen",
            "administratorOverview_largeTextSaysWhatWaitsAndOpensIt",
            "emergency_adminsSeeContactsOnlyReadOnly",
            "fieldService_adminSeesTheirGroupThenOtherGroupsOnRequest",
            "fieldService_adminWaitsForTheMonthWordPressNames",
            "fieldService_largeTextGoalCardShowsARegularPioneersLoggedHoursOrSaysTheyAreLoading",
            "fieldService_aMonthSwitchConfirmationEndsWithTheUnsavedReportsItAskedAbout",
            "fieldService_largeTextSharePdfDialogScrollsToLastGroupAndShares",
            "fieldService_participantOpensOnTheirOwnReportWithFamilyBelow",
            "infoTip_aTextTallerThanTheScreenScrollsToItsEnd",
            "moreScreen_aPublishersRowsStayReadableInTheDark",
            "noticeBoard_aDocumentIsEnoughWithATitle",
            "noticeBoard_aNoticeOpenedWhileTheTappedOneIsReadStaysOpen",
            "noticeBoard_aReaderSeesEveryNoticeAndOpensOneInFull",
            "noticeBoard_aShortNoticeIsMarkedAsReadWithoutOpeningIt",
            "noticeBoard_aTappedNotificationBringsTheNoticesIntoViewOnceUnderTheForm",
            "noticeBoard_aTappedNotificationClosesTheNoticeOpenInFullAndNoneOpensByItself",
            "noticeBoard_aTappedNotificationClosesTheNoticeThatAReaderHasOpen",
            "noticeBoard_aTappedNotificationNeverMovesAwayFromWhatIsWrittenOrFromTheirOwnScrolling",
            "noticeBoard_anElderCorrectsWhatWasNotApprovedAndSendsItAgain",
            "noticeBoard_anElderReadsThatTheFilesWentWithAClosedApp",
            "noticeBoard_anElderSendsADocumentWithATitle",
            "noticeBoard_anElderTakesBackWhatWaitsAndSendsItAgain",
            "noticeBoard_anElderTakesTheTextOffANoticeThatHasADocument",
            "overview_largeTextOffersHospitalityWhereTheTalkStands",
            "overview_monthlyReportRowOpensTheReportOrHidesUntilNextMonth",
            "overview_showsWhenThePublishersGroupCleansTheHall",
            "participantOverview_aBookedShiftOpensItsAddressAndTheWayToAllShifts",
            "participantOverview_aNoticeIsAtTheTopUntilItWasRead",
            "participantOverview_largeTextKeepsTheNextPartAndTheRowsReadable",
            "participantOverview_neverHidesAPartOfThisWeekBehindSeeAll",
            "participantOverview_showsFiveThingsUntilAllAreAskedFor",
            "settings_opensOnceAtTheCardMoreNames",
            "territoryPortfolio_offlineMapsAreOptionalAndSavedCopiesListWhenOffline",
            "territoryPreview_swipingOverAnUnzoomedMapScrollsThePage",
            "administratorReminders_largeTextExplainUnlockAndSaveReminderTime",
            "administratorSchedule_readOnlyUntilEditModeThenOffersHistory",
            "participantOverview_emptyStateSaysNothingComingUpOnce",
            "participantOverview_largeTextListsTheNextMeetingsWhenNothingIsAssigned",
            "participantOverview_largeTextNotificationsOffCardOpensSettingsOrGoesAway",
            "connectedScreen_largeTextNotificationsOffCardLeavesTheScreenRoomAndKeepsItsButtonsReachable",
            "noticeBoard_largeTextAsksBeforePostingOrTurningOff",
            "noticeBoard_largeTextElderWritesANoticeAndAChangeForApproval",
            "noticeBoard_theCoordinatorAnswersWhatWaitsAfterAQuestion",
            "noticeBoard_whatIsTypedForANoticeThatGoesIsANewNotice",
            "noticeBoard_whatIsTypedIsThereAgainAfterEveryWayOut",
            "noticeDetailDialog_staysOpenWhileOpeningFileAndShowsInlineError",
            "noticeFiles_areShownThemselvesWithoutTheirNames",
            "noticeFiles_largeTextStacksFilenameAboveWrappingOpenAndRemoveButtons",
            "notices_openingOneInFullForgetsWhatWentWrongWithItsFileBefore",
            "notices_theDocumentIsAboveTheTextAndEnoughWithoutOne",
            "scheduleHistory_largeTextConfirmsBeforeRestoringAVersion",
            "administratorSchedule_filterScrollPreservesInitialPositionAndResetsAfterChange",
            "administratorNavigation_groupsSevenScreensIntoFiveReadableSlots",
            "attendance_largeTextLetsACoordinatorEnterCountsAndSaveOnlyWhatChanged",
            "attendance_largeTextAttendantEntersOnlyTheOpenCount",
            "attendance_readOnlyPhoneShowsCountsWithoutASaveButton",
            "attendanceGraph_largeTextShowsMonthlyAveragesWithTheS88AsText",
            "attendanceGraph_darkNarrowEveryMeetingCutsTheRangeAndWaitsForUnsavedCounts",
            "attendanceGraph_narrowLargeTextSplitsMidweekAndWeekendAndNamesEveryCount",
            "attendanceGraph_narrowLargeTextPutsEachLabelUnderItsAverage",
            "administratorSchedule_largeTextKeepsHierarchyAndActionsClear",
            "administratorSchedule_weekFilterLargeTextKeepsControlsAndActionsClear",
            "circuitVisitServiceTalk_showsExternalSpeakerWithoutAssignmentAction",
            "connectLinks_largeTextCreateShareAndRevokeEachAskFirst",
            "connectedHeader_largeTextShowsCongregationSectionAndFallbackWithoutClipping",
            "connectedHeader_refreshIsOneReachableButtonThatAnnouncesProgress",
            "connectedHeader_theNumberOnTheBellIsWholeAndMovesNothing",
            "directory_largeTextStartsWithSearchAndClosedGroupsThenOpensNames",
            "legacyReminderKeys_showReconnectGuidanceAndDisableToggles",
            "legacyServer_disablesOnlyUnavailableAdvanceReminderChoices",
            "lockedAdministratorConnection_largeTextProvidesOneClearRetryAction",
            "messageBannersAnnounceStatusChanges",
            "moreScreen_listsEachScreenAsOneLargeTappableRow",
            "openSourceNotices_largeTextKeepsDialogActionReachable",
            "pairing_advancedStartsClosedAndHoldsEveryTypedField",
            "pairing_cancelledScannerPreservesAnExplicitManualDraft",
            "pairing_failedReplacementScanInvalidatesThePreviouslyLoadedCode",
            "pairing_invalidQrDoesNotDismissTheExistingRecoveryAction",
            "pairing_manualParticipantChoiceSurvivesAConnectionAttemptAndRetry",
            "pairing_manualSetupDefaultsToAdministratorAndKeepsParticipantExplicit",
            "pairing_openedConnectLinkShowsTheWebsiteAndConnectsOnlyAfterATap",
            "pairing_participantQrCannotOfferOrSubmitAdministratorMode",
            "pairing_pastedAdministratorLinkIsReviewedAsAWordPressAccountConnection",
            "pairing_pastedConnectLinkGetsTheSameReviewAndABadOneExplainsItself",
            "pairing_successfulAdminQrClearsRecoveryBannerScrollsToConnectAndLocksWordPressMode",
            "participantNavigation_largeTextUsesReadableUnclippedLabel",
            "participantReminders_largeTextExposeFourSingleLargeToggleTargets",
            "scannerContent_largeTextKeepsPreviewInsideItsViewportAndActionsReachable",
            "swapCandidateChoices_largeTextKeepControlsAlignedAcrossMixedContent",
            "swapCandidateChoices_wrappedDefaultTextAlignsFirstNameLine",
            "swapDialog_candidateLoadErrorOffersOneClearRetryState",
            "swapDialog_largeTextKeepsActionsReachableAndExposesSelection",
            "territoryDetail_largeTextKeepsReadOnlyMetadataAndRoadAlternativeReachable",
            "territoryDetail_systemBackReturnsToTheCardList",
            "territoryNavigation_largeTextUsesShortReadableUnclippedLabel",
            "territoryOpening_errorKeepsAReadableWayBack",
            "territoryPortfolio_emptyAllocatedStateExplainsTheCurrentScope",
            "myTerritories_largeTextLongTitleKeepsItsOverdueBadgeInView",
            "territoryPortfolio_largeTextKeepsReadOnlyCardsAndTappableRows",
            "territoryPreview_largeTextKeepsZoomAndFullScreenControlsReachable",
            "connectedHeader_aScreenReachedFromAnotherHasALargeNamedBackButton",
            "connectedBack_anOpenTerritoryCardClosesBeforeTheAppNavigates",
            "overview_assignmentsAndTheNextPublicTalkOpenTheirWeeksSchedule",
            "publicTalks_largeTextListsEveryUpcomingTalkWithItsMeetingRoles",
            "publicTalk_largeTextHospitalityNamesTheGroupsThatMayOffer",
            "publicTalk_largeTextOffersAndWithdrawsHospitalityOnlyAfterConfirming",
            "publicTalkEdit_namesTheGroupsThatMayOfferHospitality",
            "publicTalkEdit_loadsWhoCanHostOnItsDateAndSaysWhenThatFails",
            "publicTalkEdit_largeTextValidatesAndKeepsMediaWithTheSpeaker",
            "publicTalkEdit_largeTextDeleteAsksFirstAndSendsTheVersionShown",
            "publicTalks_offerTheEditorOnlyToPhonesThatManageTalks",
            "hallDuties_largeTextChoosesAGroupOrTheSharedCongregationForAWeek",
            "hallDuties_largeTextChoosesAmongTheCongregationsAtTheHall",
            "hallDuties_largeTextFillsUnplannedWeeksWithAPattern",
            "publicTalkCreate_largeTextChoosesTheSundayFirstThenTheTalk",
            "publicTalkExport_largeTextSharesTheChosenMonths",
            "settingsStorage_largeTextClearsTheSavedCopyAndDeletesMapsOnlyAfterConfirming",
            "settingsNotifications_largeTextSaysWhetherAllowedAndOffersOneWayToFixIt",
            "overview_largeTextTellsTheSchedulerAPartCantBeDoneOnlyWithEnoughNotice",
            "overview_aNoticeDialogWaitsForTheAssignmentsAfterARestoreButGoesWithAWipe",
            "awayDates_largeTextAddsOwnDatesAndRemovesOnlyThoseAfterConfirming",
            "administratorSchedule_publisherNoticesSitOnTopAndMarkTheirParts",
            "territoryServant_largeTextListSaysWhoHasEachCardAndOffersTheS13",
            "territoryServant_giveOutDialogGivesTheCardToItsGroupOrTheCircuitOverseer",
            "territoryServant_aDialogTheCardsChangeClosedDoesNotComeBackByItself",
            "territoryServant_markReturnedDialogKeepsTheDateBetweenGivingOutAndToday",
            "territoryServant_approvingAnOpenEndedRequestChoosesAFreeCardOfItsGroup",
            "territoryRecord_largeTextSharesTheChosenServiceYear",
        }
    ),
    "za.org.congregationassistant.ui.screens.AdminToolsScreensTest": frozenset(
        {
            "connect_aWarningOpenWhenItsListIsEmptiedDoesNotComeBackByItself",
            "connect_aWarningRestoredAfterAndroidClosedTheAppStaysWithItsConnection",
            "connect_anIphoneOrIpadGetsACodeAndItsAddressToShareOrCopy",
            "connect_disconnectingWarnsTwiceAndNeedsTheTypedName",
            "connect_theSecretaryConnectsHimselfAsAnAdministratorButNotTheCoordinator",
            "connect_thisPhoneIsNeverDisconnectedFromTheListAndDisconnectedOnesAreApart",
            "connect_withoutCodesAnAdministratorsLinkSaysWhatItGivesBeforeItIsMade",
            "publicTalks_aTalkCoordinatorSeesWhoHostsEachVisitingSpeakerAndWhoHasNoOffer",
            "requests_aFieldServiceMeetingLeadsToChangeOverseerNotTheSchedule",
            "requests_largeTextCountsEachKindAndWeekThenShowsThePartOrMarksItHandled",
            "requests_noneOpenSaysSoAndAnOlderPluginStillShowsTheOpenOnes",
            "requests_staleRequestsFromTwoPastWeeksShareOneEarlierHeading",
            "requests_thatCouldNotBeLoadedSaySoAndOfferToTryAgain",
        }
    ),
    "za.org.congregationassistant.ui.screens.DialogSavedStateTest": frozenset(
        {
            "awayDates_keepWhatWasTypedWhenARestartCountsSavesFromZero",
            "emergencyDeletionRequest_asksAgainAfterAnotherOnesDeleteWasTappedBeforeARestart",
            "emergencyFamily_showsItsOwnNameAndNotesAfterAnotherWasTypedInBeforeARestart",
            "hallCleaningWeek_showsANewerPlanInsteadOfAnOldChoice",
            "newShepherdingCall_isNotFoundByTheNextPersonConnectedOnThePhone",
            "ownEmergencyInfo_editorClosesAfterASaveWhenARestartCountsSavesFromZero",
            "ownEmergencyInfo_keepsWhatWasTypedUnderANewVersionAndStartsAgainOverOtherDetails",
            "pioneerHours_dayFormStaysOpenWhenARestartCountsSavesFromZero",
            "shepherdingCall_showsItsOwnNotesAfterAnotherCallWasTypedInBeforeARestart",
            "specialEvent_showsANewerEventInsteadOfAnOldDraftAndKeepsTypingThroughAReload",
        }
    ),
    "za.org.congregationassistant.ui.screens.EmergencyInfoRequestCardTest": frozenset(
        {
            "everyDetailOfTheRecordStandsAboveStillUpToDate",
            "theDetailsHaveTheWholeWidthInTheLargestText",
            "theLongestMessageInTheLargestTextScrollsWithAPublishersOverview",
            "theLongestMessageInTheLargestTextScrollsWithAnAdministratorsOverview",
        }
    ),
    "za.org.congregationassistant.ui.screens.FamiliesScreenTest": frozenset(
        {
            "deletingAsksFirstSaysWhatGoesAndWhyItWasRefused",
            "eachGroupShowsItsFamiliesWithWhoDoesWhat",
            "editingWaitsForTheFamilyAndSaysWhenItOrThePublishersCouldNotBeRead",
            "loadingFailedAndEmptyAreThreeDifferentThings",
            "thePeopleSwitcherBreaksNoWordOnASmallPhone",
        }
    ),
    "za.org.congregationassistant.ui.screens.DirectoryDialogPersistenceTest": frozenset(
        {
            "createDialog_persistsTypedFieldsAcrossRotationAndBackgroundRefresh",
            "editDialog_blocksDismissalAndDisablesControlsWhileSaving",
            "editDialog_persistsTypedFieldsAcrossRotationAndBackgroundRefresh",
            "editDialog_showsInlineServerErrorPreservesFieldsAndClosesOnRetrySuccess",
        }
    ),
    "za.org.congregationassistant.ui.screens.FieldServiceDraftRecompositionTest": frozenset(
        {
            "typingDoesNotRecomposeParentOrSummaryAndDraftsSurviveSearchReloadAndRotation",
        }
    ),
    "za.org.congregationassistant.ui.screens.FieldServiceGroupTurnsTest": frozenset(
        {
            "changeThisDate_startsWithWhoeversTurnItIs",
            "form_asksForTwoGroupsAndForOneGroupOnceTheTurnsEnd",
            "form_firstTurnIsNextWeekOnceTheTimeInTheFormIsPast",
            "form_largeTextKeepsTheButtonsOfTheOrder",
            "form_makesTheOrderWithButtonsAndSendsItWithTheFirstTurnShown",
            "form_offersTurnsOnlyForCartWitnessingAndWithEveryGroup",
            "groupOverseer_readsTheTurnsAndChangesNothing",
            "page_largeTextSaysWhoGoesOnTheMeetingAndOnEachDate",
            "question_inALowWindowScrollsAsAWhole",
            "skipQuestion_keepsItsChoiceButNeverForAnotherDate",
            "skipQuestion_saysWhenAnotherGroupWasChosenForTheNextDate",
            "whoseTurn_isOpenAgainAtTheSameDateAfterAQuestion",
            "whoseTurn_largeTextInALowWindowOffersEachDateItsButtons",
            "whoseTurn_saysThatTheTurnsCouldNotBeLoadedAgain",
        }
    ),
    "za.org.congregationassistant.ui.screens.FieldServiceMeetingTypesTest": frozenset(
        {
            "cartWitnessing_hasNoConductorAndNoWholeCongregation",
            "editor_aDraftKeptWhenAndroidClosedTheAppStaysWithItsMeeting",
            "exportPdf_asksForTheChosenMonths",
            "monthlyMeeting_isChosenWithSwitchersAndSendsItsPattern",
            "startTime_isEnteredInTheTimeDialogWithoutAColon",
        }
    ),
    "za.org.congregationassistant.ui.screens.FieldServiceMeetingsRotationTest": frozenset(
        {
            "awayDate_saysSoAndOffersAnotherConductorWhileWholeCongregationIsReadOnly",
            "changeOverseer_choosesTheDateThenTheBrotherAndSendsNothingElse",
            "takeTurns_buildsTheOrderWithButtonsAndSendsOnlyTheRotation",
            "wholeCongregation_isTheFirstGroupChoiceForThoseWhoManageEveryGroup",
        }
    ),
    "za.org.congregationassistant.ui.screens.FieldServiceRemindCardTest": frozenset(
        {
            "noAppStatusShowsPassiveLabelWithoutRemindButton",
            "remindButtonIsHiddenWhenNotEligible",
            "remindButtonTriggersCallbackAndTransitionsToRemindedPill",
        }
    ),
    "za.org.congregationassistant.ui.screens.EventsMemorialAndCreditTest": frozenset(
        {
            "memorial_nonCoordinatorWithSavedPartakersSeesNoClearWarning",
            "memorial_warnsAndConfirmsBeforeClearingASavedRecord",
            "creditHours_aDecimalCommaStaysADecimal",
            "event_editDialogBlocksOutsideTapAfterEditAndAllowsAfterRevert",
            "event_saysWhichMeetingsItCancels",
            "lastVisits_offerASkipToWhoIsDueAndItsUndoing",
            "lastVisits_showWhoIsDueAndEveryone",
            "memorial_refusesWhatCannotBeRightAndSendsTheCounts",
            "memorial_typedCountsComeBackOnlyBesideTheOnesTheyWereTypedOver",
            "warningBanner_showsActionNeededAndPersistsUntilDismissed",
        }
    ),
    "za.org.congregationassistant.ui.screens.GroupVisitsScreensTest": frozenset(
        {
            "coordinatorSwitchesToGroupVisitsAndLoadsThem",
            "generatedRotationIsSavedOnlyAfterAPreviewOfTheSameChoices",
            "serviceOverseerSeesGroupVisitsWithoutTheCallsSection",
        }
    ),
    "za.org.congregationassistant.ui.screens.HoursPresetStepperRowTest": frozenset(
        {
            "disabledRowIgnoresPresetAndStepperClicks",
            "presetsAndSteppersUpdateHoursAndExposeTalkBackLabels",
        }
    ),
    "za.org.congregationassistant.ui.screens.OutlineAndPartHistoryScreensTest": frozenset(
        {
            "namesForAPart_largeTextShowAndReadOutWhenEachHadItLast",
            "swapDialog_aRefusedChangeShowsWhyAlsoFarDownTheNames",
            "swapDialog_keyboardUpLeavesTheNamesTheRoomOfTheOtherButtons",
            "swapDialog_searchAndConflictFilterKeepSelectionAndRecoverFromZeroMatches",
            "talkEditor_largeTextShowsTheDatesOfAnOutlineAndNotesARepeatWithoutStoppingTheSave",
            "talkEditor_virtualizedPickersRenderBeyondFiftyItemsWithLiveCountsAndInlineBadges",
            "talkPicker_inALowWindowItsSearchScrollsWithTheRowsAndTheyHaveTheRoom",
        }
    ),
    "za.org.congregationassistant.ui.screens.OwnMeetingNoticesTest": frozenset(
        {"ownMeeting_isTheOnlyOneWithTheButtonAndTheNoticeIsSentAndTakenBack"}
    ),
    "za.org.congregationassistant.ui.screens.OwnServiceFromMoreTest": frozenset(
        {
            "auxiliaryPioneer_opensTheApplicationWhenAMonthCanBeAppliedFor",
            "auxiliaryPioneer_saysWhyWhenThereIsNothingToApplyFor",
            "auxiliaryPioneer_opensAlsoWhenTheReportCouldNotBeLoaded",
            "myReport_opensTheFormOfTheMonthThatIsDueOnceItHasLoaded",
            "myReport_showsWhatWasSentWhenNoMonthIsDue",
        }
    ),
    "za.org.congregationassistant.ui.screens.PrivacyPolicyButtonTest": frozenset(
        {
            "connectScreen_offersThePolicyBeforeAndAfterAdvancedIsOpened",
            "connectScreen_stillBringsTheWebsiteToCheckIntoViewAboveThePolicy",
            "settings_opensThePolicyInTheBrowserAtLargeText",
            "settings_withoutABrowserShowsTheAddress",
        }
    ),
    "za.org.congregationassistant.ui.screens.ScheduleDraftsScreenTest": frozenset(
        {
            "hoistedDraftBars_nameTheirScheduleAndMonthAndSayWhereToPublish",
            "overview_rendersOneUrgentRowPerScheduleAndOpensEachDraftsFirstDate",
            "plannersSchedule_marksTheNamesAndItsBarOpensThatMonth",
            "publishDialog_largeText_showsEveryNameAndWhatPublishingDoes",
            "publishDialog_publishedHandoff_showsOfflineListAndDone",
            "publishDialog_publishesNothingBeforeTheNamesAreShownNorTwice",
            "publishersSchedule_saysOnceWhatIsNotPublishedAndOffersNoPublishing",
        }
    ),
    "za.org.congregationassistant.ui.screens.ScheduleOpenAtAssignmentTest": frozenset(
        {
            "aReloadThatAddsNoticesShowsThemAtTheTopOfAListAtItsTop",
            "anotherWeekEndsTheHighlightAndComingBackStaysAtTheWeeksTop",
            "largeText_opensAtThePartOnceTheScheduleLoadsAndHighlightsItForAFewSeconds",
            "opensAtASupportRoleOrTalkBelowTheTopCardsAndWaitsForAReloadThatMayBringIt",
            "opensAtATalkRoleAServiceDutyAMidweekSupportRoleAndAWholeMeeting",
            "theirOwnScrollingWinsOverARequest",
        }
    ),
    "za.org.congregationassistant.ui.screens.SecureDialogWindowTest": frozenset(
        {
            "dialog_countsAsOpenUntilItCloses",
            "dialog_dropsTouchesMadeWhileAnotherAppCoversIt",
            "dialog_handsTheWindowBackWhenItsCheckLeaves",
            "formDialog_neverSlidesForTheKeyboard",
            "plainFormDialog_neverSlidesForTheKeyboardAtEitherWidth",
        }
    ),
    "za.org.congregationassistant.ui.screens.SelfServiceGuardsTest": frozenset(
        {
            "myTerritories_openRequestShowsPendingCardAndRestoresButtonWhenResolved",
            "overviewHeaderAndComingUp_withdrawNoticeConfirmsPreservesStateAndDisablesWhileSaving",
        }
    ),
    "za.org.congregationassistant.ui.screens.SupportTeamScheduleTest": frozenset(
        {
            "aCancelledWeekAndAWeekWithoutItsMidweekCardStillShowTheirTeam",
            "aWeekShowsItsSupportTeamOnceWithEachRoleOnOneRow",
            "aWeeksTeamFollowsTheSupportRostersRulesNotTheMeetingSchedules",
            "anEditorFillsTheEmptyRolesAndChangesEachRoleOnceForTheWeek",
            "largeText_eitherMeetingOfARoleOpensAtItsOneRowAndANoticeSaysWhichMeeting",
        }
    ),
    "za.org.congregationassistant.ui.screens.LoadErrorPanelTest": frozenset(
        {
            "attendanceDirectoryEmergencyAndFieldService_showLoadErrorPanelAndRetry",
            "hallDutiesPublicTalksScheduleAndSpecialEvents_showLoadErrorPanelAndRetry",
            "loadErrorPanel_announcesAssertivelyDisablesWhileLoadingAndRetriesOnClick",
            "territoriesScreen_portfolioCardOpenAndPreviewFailuresRetryInline",
        }
    ),
    "za.org.congregationassistant.ui.screens.MaintenanceScreenTest": frozenset(
        {
            "back_closesTheOpenedCardFirst",
            "cardOfARequest_isWhereAManagerAnswersIt_andThePublisherSeesItWaits",
            "cardSomebodyHas_isOpenedFromTheDueListAndCancelledAfterAQuestion",
            "completedCard_showsItsTicksWithoutButtonsToTheTeam",
            "completion_isNotSavedWithATimeThatIsNoWholeNumber",
            "completion_replacesSomebodyElsesOnlyAfterARefusal",
            "completionNotes_stayAfterARotationAndATick_andCloseOnceSaved",
            "emptyPlan_saysWhereTheFirstCardIsAdded",
            "noteOnlyRequest_isApprovedOnlyWithAHelperChosen",
            "overdueCard_showsItsMonthAndIsSkippedAfterAQuestion",
        }
    ),
    "za.org.congregationassistant.ui.screens.PublicTalkDialogStateRestorationTest": frozenset(
        {
            "awayTalkDelete_closesItsQuestionOnceTheTalkIsDeleted",
            "awayTalkDialog_keepsWhatWasTypedWhenAColleagueDeletesTheTalk",
            "awayTalkDialog_openedAfterAnotherTalkWasDeletedMeanwhile_showsItsOwnDetails",
            "awayTalkDialog_openedAgainAfterARestartNeverShowedIt_startsEmptyAndStaysOpen",
            "awayTalkDialog_savesWithTheVersionItWasOpenedWithAfterANewerOneLoads",
            "outlineChecklist_keepsThePersonsTicksWhenAColleagueChangesTheOutlines",
            "outlineDialog_doesNotBringBackAnOutlineAColleagueRetired",
            "ownOutlineSuggestionDialog_preservesChosenOutlinesAndQueryAcrossRecreation",
            "programmeDialogsHost_closesAfterASaveWhenARestartCountsSavesFromZero",
            "programmeDialogsHost_preservesAwayOutlineVisitingChecklistAndAutoCloseAcrossRecreation",
            "publicTalkCreateDialog_filledInForTheCircuitOverseer_keepsWhatWasTypedAcrossRecreation",
            "publicTalkCreateDialog_preservesOpenPickerAcrossRecreation",
            "publicTalkEditDialog_preservesDraftAndOpenPickersAcrossRecreationAndResetsOnNewVersion",
            "publicTalkEditDialog_restoredWithAnotherTalk_keepsThatTalksOwnDetailsAndAsksNothing",
            "publicTalksScreen_preservesOpenDialogAndCsvWithinCapAcrossRecreation",
            "visitingSpeakerDialog_takesOverAColleaguesChangesWhereNothingWasTyped",
        }
    ),
    "za.org.congregationassistant.ui.screens.TerritoryDialogPersistenceTest": frozenset(
        {
            "completeAndPersonalReturnDialogs_showInlineErrorAndPreserveNoteForRetry",
            "emergencyInviteExpiryPicker_selectsAndClearsOptionalExpiryDate",
            "personalTerritoryRequestDialog_survivesBackgroundRefreshAndRotation",
            "requestTerritoryDialog_blocksDismissalAndDisablesControlsWhileSaving",
            "requestTerritoryDialog_preservesNoteAndShowsTryAgainOnFailureThenRetries",
            "servantGiveOutAndDeclineDialogs_showInlineErrorAndRetry",
        }
    ),
    "za.org.congregationassistant.ui.screens.TerritoryTypesScreenTest": frozenset(
        {
            "approveDialog_saysWhichFreeCardIsNotHouseToHouse",
            "listOfOneType_hasNoFilterAndSaysNothingAboutHouseToHouse",
            "mixedList_showsOneTypeAtATimeAndKeepsItAcrossACardAndARecreation",
        }
    ),
    "za.org.congregationassistant.ui.screens.WeekendMeetingsScreenTest": frozenset(
        {
            "chooser_saysWhyOneIsNeededAndRefusesThatDaysChairman",
            "largeText_withoutATalkTheVisitsChairmanIsChosenFromHisRow",
            "largeText_theVisitsWeekendShowsItsProgrammeAndTheTalkThatHasToBeMoved",
            "withoutAConductorOrAVisit_nothingIsSaidAboutThem",
        }
    ),
}
EXPECTED_TOTAL_TESTS = 394
EXPECTED_API31_PASSED_TESTS = 388
RESULT_PUBLICATION_TIMEOUT_SECONDS = 15.0
RESULT_PUBLICATION_POLL_SECONDS = 0.1
RESULT_PUBLICATION_SETTLE_SECONDS = 0.5


def _test_outcome(test: ET.Element) -> str:
    if test.find("failure") is not None or test.find("error") is not None:
        return "failed"
    if test.find("skipped") is not None:
        return "skipped"
    return "passed"


def _suites(root: ET.Element) -> list[ET.Element]:
    return [root] if root.tag == "testsuite" else list(root.findall(".//testsuite"))


def _result_directory_diagnostic(results_directory: Path) -> str:
    if not results_directory.exists():
        return f"{results_directory} does not exist"
    files = sorted(
        str(path.relative_to(results_directory))
        for path in results_directory.rglob("*")
        if path.is_file()
    )
    if not files:
        return f"{results_directory} is empty"
    displayed = files[:30]
    suffix = f", ... ({len(files)} files total)" if len(files) > len(displayed) else ""
    return f"files present: {displayed}{suffix}"


def _clear_stale_result_files(results_directory: Path) -> list[Path]:
    """Remove only canonical XML reports before starting a connected run."""
    stale_result_files = sorted(results_directory.glob("TEST-*.xml"))
    for result_file in stale_result_files:
        if not result_file.is_file() and not result_file.is_symlink():
            raise ValueError(f"Refusing to remove non-file result path: {result_file}.")
        result_file.unlink()
    return stale_result_files


def _parseable_result_snapshot(
    results_directory: Path,
) -> tuple[tuple[tuple[str, bytes], ...], list[tuple[Path, bytes]]] | None:
    result_files = sorted(results_directory.glob("TEST-*.xml"))
    if not result_files:
        return None
    fingerprints: list[tuple[str, bytes]] = []
    published_results: list[tuple[Path, bytes]] = []
    for result_file in result_files:
        contents = result_file.read_bytes()
        ET.fromstring(contents)
        fingerprints.append(
            (
                result_file.name,
                hashlib.sha256(contents).digest(),
            )
        )
        published_results.append((result_file, contents))
    return tuple(fingerprints), published_results


def _wait_for_result_files(
    results_directory: Path,
    *,
    timeout_seconds: float = RESULT_PUBLICATION_TIMEOUT_SECONDS,
    poll_seconds: float = RESULT_PUBLICATION_POLL_SECONDS,
    settle_seconds: float = RESULT_PUBLICATION_SETTLE_SECONDS,
    monotonic: Callable[[], float] = time.monotonic,
    sleep: Callable[[float], None] = time.sleep,
) -> list[tuple[Path, bytes]]:
    """Wait for AGP to publish one stable, parseable XML snapshot."""
    deadline = monotonic() + timeout_seconds
    stable_fingerprint: tuple[tuple[str, bytes], ...] | None = None
    stable_since: float | None = None
    last_parse_error: ET.ParseError | OSError | None = None
    while True:
        now = monotonic()
        if now > deadline:
            break
        try:
            snapshot = _parseable_result_snapshot(results_directory)
            last_parse_error = None
        except (ET.ParseError, OSError) as error:
            snapshot = None
            last_parse_error = error

        now = monotonic()
        if now > deadline:
            break
        if snapshot is None:
            stable_fingerprint = None
            stable_since = None
        else:
            fingerprint, published_results = snapshot
            if fingerprint != stable_fingerprint:
                stable_fingerprint = fingerprint
                stable_since = now
            elif stable_since is not None and now - stable_since >= settle_seconds:
                return published_results

        remaining = deadline - now
        if remaining <= 0:
            break
        delay = min(poll_seconds, remaining)
        if stable_since is not None:
            settle_remaining = settle_seconds - (now - stable_since)
            delay = min(delay, max(settle_remaining, 0.0))
        if delay > 0:
            sleep(delay)

    diagnostic = _result_directory_diagnostic(results_directory)
    parse_diagnostic = (
        f" Last XML parse failed: {last_parse_error}." if last_parse_error else ""
    )
    raise ValueError(
        "No stable, parseable Android instrumentation XML snapshot was published "
        f"within {timeout_seconds:g} seconds; {diagnostic}.{parse_diagnostic}"
    )


def verify_results(results_directory: Path, mode: str = "api35") -> None:
    if mode not in {"api31", "api35", "api37"}:
        raise ValueError(f"Unknown instrumentation verification mode: {mode}.")
    published_results = _wait_for_result_files(results_directory)
    _verify_result_files(published_results, mode)


def _verify_result_files(
    published_results: list[tuple[Path, bytes]],
    mode: str,
) -> None:
    observed: list[tuple[str, str, str]] = []
    for result_file, contents in published_results:
        root = ET.fromstring(contents)
        failures = int(root.attrib.get("failures", "0"))
        errors = int(root.attrib.get("errors", "0"))
        skipped = int(root.attrib.get("skipped", "0"))
        if failures or errors or (mode in {"api35", "api37"} and skipped):
            raise ValueError(
                f"{result_file.name} reported failures={failures}, "
                f"errors={errors}, skipped={skipped}."
            )
        for suite in _suites(root):
            suite_name = suite.attrib.get("name", "")
            observed.extend(
                (
                    suite_name,
                    test.attrib.get("name", ""),
                    _test_outcome(test),
                )
                for test in suite.findall("testcase")
            )

    expected = {
        (REQUIRED_SUITE, test_name): (
            "passed" if mode in {"api35", "api37"} else "skipped"
        )
        for test_name in REQUIRED_TESTS
    }
    expected.update(
        {
            (suite_name, test_name): "passed"
            for suite_name, test_names in API31_EXECUTED_TESTS.items()
            for test_name in test_names
        }
    )
    if len(expected) != EXPECTED_TOTAL_TESTS:
        raise ValueError(
            "Instrumentation verifier configuration must pin exactly "
            f"{EXPECTED_TOTAL_TESTS} test keys; found {len(expected)}."
        )
    observed_keys = [(suite_name, test_name) for suite_name, test_name, _ in observed]
    observed_key_set = set(observed_keys)
    platform = {
        "api31": "API 31",
        "api35": "API 35",
        "api37": "API 37",
    }[mode]
    if len(observed_keys) != len(observed_key_set):
        duplicates = sorted(
            key for key in observed_key_set if observed_keys.count(key) > 1
        )
        raise ValueError(
            f"{platform} instrumentation contains duplicate test cases: {duplicates}."
        )
    missing = sorted(set(expected) - observed_key_set)
    unexpected = sorted(observed_key_set - set(expected))
    wrong_outcomes = sorted(
        (
            suite_name,
            test_name,
            expected[(suite_name, test_name)],
            outcome,
        )
        for suite_name, test_name, outcome in observed
        if expected.get((suite_name, test_name)) not in {None, outcome}
    )
    if missing or unexpected or wrong_outcomes:
        raise ValueError(
            f"{platform} instrumentation did not run the exact test matrix; "
            f"missing={missing}, unexpected={unexpected}, "
            f"wrong_outcomes={wrong_outcomes}."
        )


def _describe_failures(results_directory: Path) -> str:
    """Name each failed test with the start of its error; Gradle's console output does not."""
    described: list[str] = []
    for result_file in sorted(results_directory.glob("TEST-*.xml")):
        for suite in _suites(ET.parse(result_file).getroot()):
            for test in suite.findall("testcase"):
                if _test_outcome(test) != "failed":
                    continue
                error = test.find("failure")
                if error is None:
                    error = test.find("error")
                text = (error.text or error.attrib.get("message", "")).strip()
                described.append(
                    f"FAILED {test.attrib.get('classname') or suite.attrib.get('name', '')}"
                    f".{test.attrib.get('name', '')}\n"
                    + "\n".join(f"  {line}" for line in text.splitlines()[:25])
                )
    if described:
        return f"{len(described)} failed test(s):\n\n" + "\n\n".join(described)
    return (
        "The results name no failed test; the run may have stopped early. "
        + _result_directory_diagnostic(results_directory)
    )


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("results_directory", type=Path)
    parser.add_argument(
        "--mode",
        choices=("api31", "api35", "api37"),
        default="api35",
        help="Exact instrumentation policy to enforce.",
    )
    parser.add_argument(
        "--clear-stale-results",
        action="store_true",
        help="Remove canonical XML from the prior run, then exit.",
    )
    parser.add_argument(
        "--list-failures",
        action="store_true",
        help="Print the failed tests of a run that already failed, then exit.",
    )
    args = parser.parse_args()
    try:
        if args.list_failures:
            print(_describe_failures(args.results_directory))
            return 0
        if args.clear_stale_results:
            removed = _clear_stale_result_files(args.results_directory)
            print(f"Removed {len(removed)} stale instrumentation XML result(s).")
            return 0
        verify_results(args.results_directory, args.mode)
    except (ET.ParseError, OSError, ValueError) as error:
        print(f"Instrumentation verification failed: {error}", file=sys.stderr)
        return 1
    if args.mode == "api31":
        print(
            f"Instrumentation verification passed with exactly "
            f"{EXPECTED_API31_PASSED_TESTS} minimum-SDK "
            "tests executed and six Android-15-only Keystore tests skipped."
        )
    else:
        platform = "API 37" if args.mode == "api37" else "API 35"
        print(
            f"Instrumentation verification passed with exactly "
            f"{EXPECTED_TOTAL_TESTS} {platform} "
            "tests executed, including every credential-boundary case."
        )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
