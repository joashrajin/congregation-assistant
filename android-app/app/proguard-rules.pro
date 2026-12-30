# No reflection-based application models are used. Keep this file intentionally
# small so release builds can shrink everything that is not part of the app API.

# MainActivity calls enableEdgeToEdge(), which is androidx.activity's
# EdgeToEdge.enable. Without this rule R8 inlines that call into
# MainActivity.onCreate and removes the EdgeToEdge class, so the release DEX
# holds no call to it, although Google Play's "Edge-to-edge may not display
# for all users" recommendation asks apps for exactly that call. Keeping the
# method keeps the call a real call; it changes nothing at run time. The two
# -keepnames lines keep its parameter types readable as well, so the call
# reads the same with or without the R8 mapping file.
-keep class androidx.activity.EdgeToEdge {
    public static void enable(androidx.activity.ComponentActivity, androidx.activity.SystemBarStyle, androidx.activity.SystemBarStyle);
}
-keepnames class androidx.activity.ComponentActivity
-keepnames class androidx.activity.SystemBarStyle
