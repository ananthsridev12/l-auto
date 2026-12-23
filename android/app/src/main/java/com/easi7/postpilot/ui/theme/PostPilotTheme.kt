package com.easi7.postpilot.ui.theme

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color

// Matches linkedin-scheduler/assets/css/style.css's brand color
// variables — same purple as the web app and the app icon, rather
// than Compose's default Material purple.
val Brand = Color(0xFF5B4FE8)
val BrandHover = Color(0xFF4438C7)
val Accent = Color(0xFFFF6B57)

private val LightColors = lightColorScheme(
    primary = Brand,
    onPrimary = Color.White,
    secondary = Accent,
    onSecondary = Color.White
)

private val DarkColors = darkColorScheme(
    primary = Brand,
    onPrimary = Color.White,
    secondary = Accent,
    onSecondary = Color.White
)

@Composable
fun PostPilotTheme(content: @Composable () -> Unit) {
    val colors = if (isSystemInDarkTheme()) DarkColors else LightColors
    MaterialTheme(colorScheme = colors, content = content)
}
