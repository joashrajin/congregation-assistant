package za.org.congregationassistant.ui.theme

import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.graphics.vector.addPathNodes
import androidx.compose.ui.unit.dp

/**
 * Small set of hand-built Material-style icons. Kept local so the app has no
 * dependency on the icons artifact; icons are tinted by
 * [androidx.compose.material3.LocalContentColor] when rendered through
 * [androidx.compose.material3.Icon].
 */
internal object AppIcons {
    val CheckCircle: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.CheckCircle",
            pathData = "M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 " +
                "2zm-2 15l-5-5 1.41-1.41L10 14.17l7.59-7.59L19 8l-9 9z",
        )
    }

    val Check: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Check",
            pathData = "M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z",
        )
    }

    val Warning: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Warning",
            pathData = "M1 21h22L12 2 1 21zm12-3h-2v-2h2v2zm0-4h-2v-4h2v4z",
        )
    }

    val Cancel: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Cancel",
            pathData = "M12 2C6.47 2 2 6.47 2 12s4.47 10 10 10 10-4.47 10-10S17.53 2 12 " +
                "2zm5 13.59L15.59 17 12 13.41 8.41 17 7 15.59 10.59 12 7 8.41 8.41 7 12 " +
                "10.59 15.59 7 17 8.41 13.41 12 17 15.59z",
        )
    }

    val CalendarToday: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.CalendarToday",
            pathData = "M20 3h-1V1h-2v2H7V1H5v2H4c-1.1 0-2 .9-2 2v16c0 1.1.9 2 2 2h16c1.1 " +
                "0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 18H4V8h16v13z",
        )
    }

    val Info: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Info",
            pathData = "M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 " +
                "2zm1 15h-2v-6h2v6zm0-8h-2V7h2v2z",
        )
    }

    val ChevronLeft: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.ChevronLeft",
            pathData = "M15.41 7.41L14 6l-6 6 6 6 1.41-1.41L10.83 12z",
        )
    }

    val ChevronRight: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.ChevronRight",
            pathData = "M10 6L8.59 7.41 13.17 12l-4.58 4.59L10 18l6-6z",
        )
    }

    val ArrowBack: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.ArrowBack",
            pathData = "M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20v-2z",
        )
    }

    val MoreHoriz: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.MoreHoriz",
            pathData = "M6 10c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm12 0c-1.1 0-2 .9-2 " +
                "2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm-6 0c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2z",
        )
    }

    val Search: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Search",
            pathData = "M15.5 14h-.79l-.28-.27C15.41 12.59 16 11.11 16 9.5 16 5.91 13.09 3 9.5 3S3 " +
                "5.91 3 9.5 5.91 16 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 " +
                "19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z",
        )
    }

    val Close: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Close",
            pathData = "M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 " +
                "17.59 19 19 17.59 13.41 12z",
        )
    }

    val ExpandMore: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.ExpandMore",
            pathData = "M16.59 8.59L12 13.17 7.41 8.59 6 10l6 6 6-6z",
        )
    }

    val ExpandLess: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.ExpandLess",
            pathData = "M12 8l-6 6 1.41 1.41L12 10.83l4.59 4.58L18 14z",
        )
    }

    val Flight: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Flight",
            pathData = "M21 16v-2l-8-5V3.5c0-.83-.67-1.5-1.5-1.5S10 2.67 10 3.5V9l-8 5v2l8-2.5V19l-2 1.5V22l3.5-1 3.5 1v-1.5L13 19v-5.5l8 2.5z",
        )
    }

    val Article: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Article",
            pathData = "M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z",
        )
    }

    val Videocam: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Videocam",
            pathData = "M17 10.5V7c0-.55-.45-1-1-1H4c-.55 0-1 .45-1 1v10c0 .55.45 1 1 1h12c.55 0 1-.45 1-1v-3.5l4 4v-11l-4 4z",
        )
    }

    val Description: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Description",
            pathData = "M14 2H6c-1.1 0-1.99.9-1.99 2L4 20c0 1.1.89 2 1.99 2H18c1.1 0 2-.9 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z",
        )
    }

    val Image: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Image",
            pathData = "M21 19V5c0-1.1-.9-2-2-2H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2zM8.5 13.5l2.5 3.01L14.5 12l4.5 6H5l3.5-4.5z",
        )
    }

    val Campaign: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Campaign",
            pathData = "M18 11c0-1.66-1.34-3-3-3h-1.09l-3.32-3.32A1 1 0 0 0 9 5.39V12H7c-1.1 0-2 .9-2 2v2c0 1.1.9 2 2 2h2v3.61c0 .89 1.08 1.34 1.71.71L13.91 19H15c1.66 0 3-1.34 3-3v-5z",
        )
    }

    val Broom: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Broom",
            pathData = "M19.36 2.64A1 1 0 0 0 18 2.64l-6.2 6.2a.996.996 0 0 0 0 1.41l.71.71L3 20.41l.59.59L13.06 11.5l.71.71c.39.39 1.02.39 1.41 0l6.2-6.2c.37-.38.37-1.01-.02-1.37z",
        )
    }

    val Mic: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Mic",
            pathData = "M12 14c1.66 0 3-1.34 3-3V5c0-1.66-1.34-3-3-3S9 3.34 9 5v6c0 1.66 1.34 3 3 3zm5.3-3c0 3-2.54 5.1-5.3 5.1S6.7 14 6.7 11H5c0 3.41 2.72 6.23 6 6.72V21h2v-3.28c3.28-.48 6-3.3 6-6.72h-1.7z",
        )
    }

    val TextSize: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.TextSize",
            pathData = "M9 4v3h5v12h3V7h5V4H9zm-6 8h3v7h3v-7h3V9H3v3z",
        )
    }

    val Refresh: ImageVector by lazy {
        materialIcon(
            name = "AppIcons.Refresh",
            pathData = "M17.65 6.35A7.958 7.958 0 0 0 12 4c-4.42 0-7.99 3.58-7.99 8s3.57 8 7.99 8" +
                "c3.73 0 6.84-2.55 7.73-6h-2.08A5.99 5.99 0 0 1 12 18c-3.31 0-6-2.69-6-6s2.69-6 " +
                "6-6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35z",
        )
    }

    private fun materialIcon(name: String, pathData: String): ImageVector =
        ImageVector.Builder(
            name = name,
            defaultWidth = 24.dp,
            defaultHeight = 24.dp,
            viewportWidth = 24f,
            viewportHeight = 24f,
        )
            .addPath(pathData = addPathNodes(pathData), fill = SolidColor(Color.Black))
            .build()
}
