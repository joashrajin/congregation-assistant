package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import za.org.congregationassistant.data.EmergencyInfoRequest
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.theme.Dimens

internal const val EMERGENCY_REQUEST_CARD_TAG = "overview-emergency-request"
internal const val EMERGENCY_REQUEST_OPEN_TAG = "overview-emergency-request-open"

/** What the card asks: to look over what WordPress has, or to fill it in. */
internal fun emergencyRequestTitle(request: EmergencyInfoRequest): String =
    if (request.hasRecord) "Review family emergency info" else "Enter family emergency info"

internal fun emergencyRequestButton(request: EmergencyInfoRequest): String =
    if (request.hasRecord) "Review emergency info" else "Enter emergency info"

/**
 * The congregation's request on the Overview, as an item of its list: a long message in large
 * letters then scrolls with the page instead of taking all of it. It goes once the family has
 * saved or confirmed its emergency info.
 */
internal fun LazyListScope.emergencyRequestItem(request: EmergencyInfoRequest?, onOpen: () -> Unit) {
    if (request == null) return
    item(key = "emergency-info-request") { InPage { EmergencyInfoRequestCard(request, onOpen) } }
}

@Composable
private fun EmergencyInfoRequestCard(request: EmergencyInfoRequest, onOpen: () -> Unit) {
    AppCard(modifier = Modifier.testTag(EMERGENCY_REQUEST_CARD_TAG)) {
        Text(
            emergencyRequestTitle(request),
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        Text(request.message, style = MaterialTheme.typography.bodyLarge)
        if (request.familyName.isNotEmpty()) {
            Text(
                "Family: ${request.familyName}",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        Button(
            onClick = onOpen,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.buttonHeight)
                .testTag(EMERGENCY_REQUEST_OPEN_TAG),
        ) { Text(emergencyRequestButton(request)) }
    }
}
