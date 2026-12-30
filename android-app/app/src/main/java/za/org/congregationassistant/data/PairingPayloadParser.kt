package za.org.congregationassistant.data

import org.json.JSONObject
import java.net.URI
import java.net.URLDecoder

object PairingPayloadParser {
    private val codePattern = Regex("^[A-Za-z0-9_-]{43}$")

    fun fromQr(raw: String): PairingDetails {
        val payload = try {
            parseShallowJson(raw.trim()) { JSONObject(it) }
        } catch (_: Exception) {
            throw IllegalArgumentException("This is not a Congregation Assistant pairing code.")
        }
        if (payload.opt("version") != PAIRING_CONTRACT_VERSION) {
            throw IllegalArgumentException("This pairing code uses an unsupported version.")
        }
        val keys = payload.keys().asSequence().toSet()
        if (keys != QR_KEYS) {
            throw IllegalArgumentException("This pairing code has an invalid format.")
        }
        if (
            payload.opt("server") !is String ||
            payload.opt("pairingCode") !is String ||
            payload.opt("mode") !is String
        ) {
            throw IllegalArgumentException("This pairing code has an invalid format.")
        }
        if (payload.opt("clientType") != ANDROID_CLIENT_TYPE) {
            throw IllegalArgumentException("This pairing code is not for the Android app.")
        }
        return fromManual(
            server = payload.getString("server"),
            pairingCode = payload.getString("pairingCode"),
            mode = try {
                DeviceMode.fromWire(payload.getString("mode"))
            } catch (_: Exception) {
                throw IllegalArgumentException("This pairing code has an invalid connection type.")
            },
        )
    }

    fun fromManual(
        server: String,
        pairingCode: String,
        mode: DeviceMode,
    ): PairingDetails {
        val normalizedServer = validateServer(server)
        val normalizedCode = pairingCode.filterNot(Char::isWhitespace)
        if (!codePattern.matches(normalizedCode)) {
            throw IllegalArgumentException("Enter the complete 43-character pairing code.")
        }
        return PairingDetails(
            server = normalizedServer,
            pairingCode = normalizedCode,
            mode = mode,
            contractVersion = PAIRING_CONTRACT_VERSION,
        )
    }

    fun validateServer(raw: String): String {
        val uri = try {
            URI(raw.trim())
        } catch (_: Exception) {
            throw IllegalArgumentException("Enter a valid server address.")
        }
        val path = uri.path?.trimEnd('/') ?: ""
        val safe = uri.scheme.equals("https", ignoreCase = true) &&
            !uri.host.isNullOrBlank() &&
            uri.rawUserInfo == null &&
            uri.rawQuery == null &&
            uri.rawFragment == null &&
            uri.rawPath == uri.path &&
            uri.normalize().path == uri.path &&
            (uri.port == -1 || uri.port in 1..65535) &&
            path.endsWith("/clm-mobile/v1")
        if (!safe) {
            throw IllegalArgumentException("Use the HTTPS mobile server address shown in WordPress.")
        }
        return "https://${httpsAuthority(uri)}$path"
    }

    /** An HTTPS address's host and its port when that is not 443, as [siteOf] compares them. */
    private fun httpsAuthority(uri: URI): String = buildString {
        // Android/Java URI implementations may return a bracketed or
        // unbracketed IPv6 host. Normalize either form before adding the
        // single bracket pair required in an HTTPS authority.
        val host = uri.host.removePrefix("[").removeSuffix("]").lowercase()
        append(if (':' in host) "[$host]" else host)
        if (uri.port != -1 && uri.port != 443) append(":${uri.port}")
    }

    /**
     * The website of the iPhone/iPad web app address WordPress sends with a new code (plugin
     * 0.1.230), in the form [siteOf] gives, so the two can be compared: a code is only shown
     * with an address on the site this phone is connected to. Null when the address is not a
     * plain HTTPS one, held to the rules a connect link's page address is.
     */
    fun siteOfWebApp(raw: String): String? {
        if (raw.length > MAX_CONNECT_LINK_LENGTH || raw.any { it.isWhitespace() || Character.isISOControl(it.code) }) {
            return null
        }
        val uri = try {
            URI(raw)
        } catch (_: Exception) {
            return null
        }
        val safe = uri.scheme.equals("https", ignoreCase = true) &&
            !uri.host.isNullOrBlank() &&
            uri.rawUserInfo == null &&
            uri.rawFragment == null &&
            uri.rawPath.orEmpty().startsWith("/") &&
            uri.rawPath == uri.path &&
            uri.normalize().path == uri.path &&
            (uri.port == -1 || uri.port in 1..65535)
        return if (safe) httpsAuthority(uri) else null
    }

    /**
     * A connect link, in either of its two forms:
     *
     * - the app link the connect page opens,
     *   `congregation-assistant://connect?server=<https mobile address>&code=<code>`;
     * - the link itself, pasted under Advanced,
     *   `https://<site>/clm/connect/#c=<code>&r=<mobile REST path>`, whose
     *   server is that same website.
     *
     * Each names one person's single-use code. A publisher's makes a participant
     * connection. An administrator's (plugin 0.1.230) is marked `m=a` in the link
     * and `mode=admin` in the app link, and makes a WordPress account connection,
     * through the same pairing as a typed administrator code, screen lock and all.
     * Any other marker is refused. The mark only says which pairing to ask for:
     * WordPress pairs a code only in the mode it was made for. Nothing here contacts
     * the server: the person still sees the website and taps Connect before the
     * code is used.
     */
    fun fromConnectLink(raw: String): PairingDetails {
        val text = raw.trim()
        require(text.length <= MAX_CONNECT_LINK_LENGTH && text.none { it.isWhitespace() || Character.isISOControl(it.code) }) {
            INVALID_CONNECT_LINK
        }
        val uri = try {
            URI(text)
        } catch (_: Exception) {
            throw IllegalArgumentException(INVALID_CONNECT_LINK)
        }
        val parts = when {
            uri.scheme.equals(CONNECT_LINK_SCHEME, ignoreCase = true) -> appLinkParts(uri)
            uri.scheme.equals("https", ignoreCase = true) -> pageLinkParts(uri)
            else -> throw IllegalArgumentException(INVALID_CONNECT_LINK)
        }
        return try {
            fromManual(server = parts.server, pairingCode = parts.code, mode = parts.mode)
        } catch (_: IllegalArgumentException) {
            throw IllegalArgumentException(INVALID_CONNECT_LINK)
        }
    }

    /** Whether [raw] looks like a connect link rather than a QR payload. */
    fun isConnectLink(raw: String): Boolean {
        val text = raw.trimStart()
        return text.startsWith("$CONNECT_LINK_SCHEME:", ignoreCase = true) ||
            text.startsWith("https:", ignoreCase = true)
    }

    /**
     * What a connect link names: where it connects, the code, and which pairing it asks for. Not a
     * data class, so the code never ends up in a printed value.
     */
    private class ConnectLinkParts(val server: String, val code: String, val mode: DeviceMode)

    private fun appLinkParts(uri: URI): ConnectLinkParts {
        require(
            uri.rawAuthority.equals(CONNECT_LINK_HOST, ignoreCase = true) &&
                uri.host.equals(CONNECT_LINK_HOST, ignoreCase = true) &&
                uri.port == -1 &&
                uri.rawUserInfo == null &&
                uri.rawPath.isNullOrEmpty() &&
                uri.rawFragment == null,
        ) { INVALID_CONNECT_LINK }
        val query = exactParameters(uri.rawQuery, setOf("server", "code"), optional = APP_LINK_MODE_KEY)
        return ConnectLinkParts(
            server = query.getValue("server"),
            code = query.getValue("code"),
            mode = linkMode(query[APP_LINK_MODE_KEY], ADMIN_APP_LINK_MODE),
        )
    }

    private fun pageLinkParts(uri: URI): ConnectLinkParts {
        val path = uri.rawPath.orEmpty()
        require(
            !uri.host.isNullOrBlank() &&
                uri.rawUserInfo == null &&
                uri.rawPath == uri.path &&
                uri.normalize().path == uri.path &&
                // A query is ignored: messaging apps add tracking parameters to shared links.
                (path.endsWith(CONNECT_PAGE_PATH) || path.endsWith(CONNECT_PAGE_PATH.trimEnd('/'))),
        ) { INVALID_CONNECT_LINK }
        val fragment = exactParameters(uri.rawFragment, setOf("c", "r"), optional = PAGE_LINK_MODE_KEY)
        val restPath = fragment.getValue("r")
        require(restPath.startsWith("/") && !restPath.startsWith("//")) { INVALID_CONNECT_LINK }
        val authority = uri.rawAuthority ?: throw IllegalArgumentException(INVALID_CONNECT_LINK)
        // The server is the link's own website: only the REST path travels in the link.
        return ConnectLinkParts(
            server = "https://$authority$restPath",
            code = fragment.getValue("c"),
            mode = linkMode(fragment[PAGE_LINK_MODE_KEY], ADMIN_PAGE_LINK_MODE),
        )
    }

    /**
     * The pairing a link's marker asks for: none is a publisher's link, as every link was before
     * plugin 0.1.230; exactly [admin] is an administrator's. Anything else is a changed link.
     */
    private fun linkMode(marker: String?, admin: String): DeviceMode = when (marker) {
        null -> DeviceMode.PARTICIPANT
        admin -> DeviceMode.ADMIN
        else -> throw IllegalArgumentException(INVALID_CONNECT_LINK)
    }

    /** Decodes `a=1&b=2` holding exactly [keys], each once, and at most the [optional] key besides. */
    private fun exactParameters(raw: String?, keys: Set<String>, optional: String): Map<String, String> {
        require(!raw.isNullOrEmpty()) { INVALID_CONNECT_LINK }
        val pairs = raw.split('&').map { part ->
            val index = part.indexOf('=')
            require(index > 0) { INVALID_CONNECT_LINK }
            val name = part.substring(0, index)
            val value = part.substring(index + 1)
            // Encoded values never carry '+', so a '+' is a changed link, not a space.
            require('+' !in value) { INVALID_CONNECT_LINK }
            name to try {
                URLDecoder.decode(value, Charsets.UTF_8.name())
            } catch (_: IllegalArgumentException) {
                throw IllegalArgumentException(INVALID_CONNECT_LINK)
            }
        }
        val names = pairs.map { it.first }
        require(names.distinct().size == names.size) { INVALID_CONNECT_LINK }
        require(names.toSet() == keys || names.toSet() == keys + optional) { INVALID_CONNECT_LINK }
        return pairs.toMap()
    }

    /**
     * The website a server address belongs to, for the person to check before
     * connecting: its host, and its port when that is not the usual one. Null
     * when the address is not one this app would connect to.
     */
    fun siteOf(server: String): String? =
        try {
            URI(validateServer(server)).rawAuthority
        } catch (_: Exception) {
            null
        }

    /** The app link the connect page opens; MainActivity accepts only this scheme and host from outside. */
    const val CONNECT_LINK_SCHEME = "congregation-assistant"
    const val CONNECT_LINK_HOST = "connect"
    private const val CONNECT_PAGE_PATH = "/clm/connect/"

    /** An administrator's connect link (plugin 0.1.230): `m=a` after "#", and `mode=admin` in the app link. */
    private const val PAGE_LINK_MODE_KEY = "m"
    private const val ADMIN_PAGE_LINK_MODE = "a"
    private const val APP_LINK_MODE_KEY = "mode"
    private const val ADMIN_APP_LINK_MODE = "admin"
    private const val MAX_CONNECT_LINK_LENGTH = 1024
    private const val INVALID_CONNECT_LINK = "This connect link is incomplete or was changed. Ask for a new link."
    private const val PAIRING_CONTRACT_VERSION = 2
    private const val ANDROID_CLIENT_TYPE = "android"
    private val QR_KEYS =
        setOf("version", "server", "pairingCode", "mode", "clientType")
}
