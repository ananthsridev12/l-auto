package com.easi7.postpilot

import android.content.Intent
import android.net.Uri
import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.viewModels
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.navigation.NavType
import androidx.navigation.compose.NavHost
import androidx.navigation.compose.composable
import androidx.navigation.compose.rememberNavController
import androidx.navigation.navArgument
import com.easi7.postpilot.ui.CreatePostScreen
import com.easi7.postpilot.ui.LoginScreen
import com.easi7.postpilot.ui.PostDetailScreen
import com.easi7.postpilot.ui.PostListScreen
import com.easi7.postpilot.ui.PostPilotViewModel
import com.easi7.postpilot.ui.theme.PostPilotTheme

// Single-Activity app (standard for Compose) — launchMode="singleTask"
// in the manifest plus the OAuth redirect intent-filter both point
// here, so the Custom Tab's redirect back into the app arrives as a
// fresh onNewIntent() call on this same instance rather than spawning
// a second Activity/task. See data/OAuthClient.kt for the actual token
// exchange this hands off to.
class MainActivity : ComponentActivity() {

    private val viewModel: PostPilotViewModel by viewModels()

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        handleIntentIfAuthRedirect(intent)

        setContent {
            PostPilotTheme {
                val navController = rememberNavController()
                val isLoggedIn by viewModel.isLoggedIn.collectAsState()

                NavHost(
                    navController = navController,
                    startDestination = if (isLoggedIn) "posts" else "login"
                ) {
                    composable("login") {
                        LoginScreen(viewModel)
                    }
                    composable("posts") {
                        PostListScreen(
                            viewModel = viewModel,
                            onCreatePost = { navController.navigate("create_post") },
                            onOpenPost = { id -> navController.navigate("post/$id") },
                            onLogout = {
                                navController.navigate("login") {
                                    popUpTo(0)
                                }
                            }
                        )
                    }
                    composable("create_post") {
                        CreatePostScreen(
                            viewModel = viewModel,
                            onDone = { navController.popBackStack() },
                            onBack = { navController.popBackStack() }
                        )
                    }
                    composable(
                        "post/{postId}",
                        arguments = listOf(navArgument("postId") { type = NavType.IntType })
                    ) { backStackEntry ->
                        val postId = backStackEntry.arguments?.getInt("postId") ?: 0
                        PostDetailScreen(
                            viewModel = viewModel,
                            postId = postId,
                            onBack = { navController.popBackStack() }
                        )
                    }
                }

                // Login only ever transitions forward by the ViewModel's
                // own state (set once the token exchange in
                // handleAuthRedirect succeeds) — this reacts to that by
                // moving the nav graph off "login" rather than the
                // login screen needing to know about navigation itself.
                LaunchedEffect(isLoggedIn) {
                    if (isLoggedIn && navController.currentDestination?.route == "login") {
                        navController.navigate("posts") { popUpTo(0) }
                    }
                }
            }
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        handleIntentIfAuthRedirect(intent)
    }

    private fun handleIntentIfAuthRedirect(intent: Intent?) {
        val data: Uri? = intent?.data
        if (data != null && data.scheme == BuildConfig.OAUTH_REDIRECT_URI.substringBefore(':')) {
            viewModel.handleAuthRedirect(data)
        }
    }
}
