package za.org.congregationassistant.data

/** Immutable models for maintenance task cards (contracts/fixtures/mobile-maintenance-v1.json). */
data class MaintenancePerson(
    val participantId: String,
    val displayName: String,
)

data class MaintenanceContacts(
    val khcId: String? = null,
    val khcName: String? = null,
    val khcActive: Boolean = false,
    val assistantId: String? = null,
    val assistantName: String? = null,
    val assistantActive: Boolean = false,
)

data class MaintenanceCategory(
    val key: String,
    val label: String,
)

data class MaintenanceChecklistItem(
    val id: String,
    val text: String,
)

data class MaintenanceChecklistSection(
    val heading: String,
    val items: List<MaintenanceChecklistItem>,
    val notes: List<String>,
)

data class MaintenanceChecklistEntry(
    val status: String,
    val updatedAt: String? = null,
    val participantId: String? = null,
)

data class MaintenanceHelperRequest(
    val id: String,
    val assignmentId: String,
    val requestedById: String,
    val requestedByName: String,
    val requestedPeople: List<MaintenancePerson>,
    val note: String,
    val status: String,
    val handledAt: String? = null,
    val createdAt: String = "",
)

data class MaintenanceCongregation(
    val id: Int,
    val name: String,
)

data class MaintenanceAssignment(
    val id: String,
    val cardId: String,
    val cardCode: String,
    val cardTitle: String,
    val category: String,
    val frequencyMonths: Int,
    val isHighRisk: Boolean,
    val reminders: List<String>,
    val checklist: List<MaintenanceChecklistSection>,
    val checklistState: Map<String, MaintenanceChecklistEntry>,
    val progressTicked: Int,
    val progressTotal: Int,
    val hasSourcePdf: Boolean,
    val mainAssigneeId: String,
    val mainAssigneeName: String,
    val congregationId: Int? = null,
    val congregationName: String? = null,
    val helpers: List<MaintenancePerson>,
    val dueDate: String?,
    val scheduledMonth: String?,
    val instructionsNote: String,
    val status: String,
    val completedDate: String?,
    val durationMinutes: Int?,
    val volunteerCount: Int?,
    val repairNotes: String,
    val completedAt: String?,
    val recordedAt: String?,
    val canTickChecklist: Boolean,
    val canComplete: Boolean,
    val canRequestHelp: Boolean,
    val canRecord: Boolean,
    val helperRequests: List<MaintenanceHelperRequest>,
    val rowVersion: Int,
    val createdAt: String = "",
    val updatedAt: String = "",
)

data class MaintenanceDueCard(
    val cardId: String,
    val code: String,
    val title: String,
    val category: String,
    val categoryLabel: String,
    val frequencyMonths: Int,
    val isHighRisk: Boolean,
    val scheduledMonth: String,
    val lastCompleted: String? = null,
    /** "2026-10": the oldest planned month that is not done yet, this month or an earlier one. */
    val dueMonth: String? = null,
    /** [dueMonth] is over, and the card was neither done nor skipped. */
    val overdue: Boolean = false,
    /** Who has the card since an earlier month and has not done it yet, and that assignment. */
    val assignedTo: String? = null,
    val assignmentId: String? = null,
    /** The card's revision, sent with a skip so a card changed meanwhile is not skipped unseen. */
    val rowVersion: Int? = null,
)

data class MaintenanceCardSummary(
    val id: String,
    val code: String,
    val title: String,
    val category: String,
    val categoryLabel: String,
    val frequencyMonths: Int,
    val isHighRisk: Boolean,
    val hasSourcePdf: Boolean,
    val active: Boolean,
    val congregationId: Int? = null,
    val congregationName: String? = null,
    val rowVersion: Int? = null,
)

data class MaintenanceOverview(
    val currentMonth: String,
    val isManager: Boolean,
    val canPickHelperNames: Boolean,
    val contacts: MaintenanceContacts,
    val categories: List<MaintenanceCategory>,
    val congregations: List<MaintenanceCongregation> = emptyList(),
    val myAssignments: List<MaintenanceAssignment>,
    val dueCards: List<MaintenanceDueCard>,
    val managedAssignments: List<MaintenanceAssignment>,
    val openRequests: List<MaintenanceHelperRequest>,
    val cards: List<MaintenanceCardSummary>,
)

data class MaintenancePdf(
    override val bytes: ByteArray,
    override val fileName: String,
) : SharedPdfFile
