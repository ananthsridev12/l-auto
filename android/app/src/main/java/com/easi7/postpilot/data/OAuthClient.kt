package com.easi7.postpilot.data

import android.net.Uri
import android.util.Base64
import com.easi7.postpilot.BuildConfig
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.security.MessageDigest
import java.security.SecureRandom

private val JSON_MEDIA_TYPE = "application/json".toMediaType()

// OAuth 2.1 + PKCE against this app's own server (includes/oauth_server.php)
// — the same authorization server built for the Claude/ChatGPT MCP
// connector. token_endpoint_auth_method is always "none" (a public
// client): a native app can't keep a client_secret confidential since
// the APK itself can be decompiled, so there's deliberately no secret
// to manage here at all — PKCE's code_verifier is what actually proves
// this exchange came from the same app instance that started it.
class OAuthClient(private val http: OkHttpClient, private val tokenStore: TokenStore) {

    data class AuthorizationRequest(val url: String, val codeVerifier: String, val state: String)

    // Registers this app as an OAuth client once per install (RFC 7591
    // Dynamic Client Registration) and caches the result — every
    // subsequent login reuses the same client_id instead of piling up a
    // new mcp_oauth_clients row on the server per login.
    suspend fun ensureClientId(): String = withContext(Dispatchers.IO) {
        tokenStore.oauthClientId?.let { return@withContext it }

        val body = JSONObject().apply {
            put("redirect_uris", listOf(BuildConfig.OAUTH_REDIRECT_URI))
            put("token_endpoint_auth_method", "none")
            put("client_name", "PostPilot Android")
        }
        val request = Request.Builder()
            .url("${BuildConfig.APP_BASE_URL}/oauth/register.php")
            .post(body.toString().toRequestBody(JSON_MEDIA_TYPE))
            .build()
        http.newCall(request).execute().use { response ->
            val responseBody = response.body?.string().orEmpty()
            if (!response.isSuccessful) {
                throw OAuthException("Could not register with the server (HTTP ${response.code}): $responseBody")
            }
            val clientId = JSONObject(responseBody).getString("client_id")
            tokenStore.oauthClientId = clientId
            clientId
        }
    }

    // Builds the /oauth/authorize URL to open in a Custom Tab, and
    // stashes the PKCE verifier + state for the redirect to pick back
    // up — see TokenStore's own doc comment for why those need to
    // survive a possible process death while the Custom Tab has focus.
    suspend fun buildAuthorizationRequest(): AuthorizationRequest {
        val clientId = ensureClientId()
        val codeVerifier = randomUrlSafeString(64)
        val codeChallenge = base64UrlEncode(MessageDigest.getInstance("SHA-256").digest(codeVerifier.toByteArray(Charsets.US_ASCII)))
        val state = randomUrlSafeString(24)

        tokenStore.pendingCodeVerifier = codeVerifier
        tokenStore.pendingState = state

        val url = Uri.parse("${BuildConfig.APP_BASE_URL}/oauth/authorize.php").buildUpon()
            .appendQueryParameter("response_type", "code")
            .appendQueryParameter("client_id", clientId)
            .appendQueryParameter("redirect_uri", BuildConfig.OAUTH_REDIRECT_URI)
            .appendQueryParameter("state", state)
            .appendQueryParameter("code_challenge", codeChallenge)
            .appendQueryParameter("code_challenge_method", "S256")
            .build()
            .toString()

        return AuthorizationRequest(url, codeVerifier, state)
    }

    // Called from MainActivity.onNewIntent once the Custom Tab redirects
    // back to this app. Validates state, exchanges the code, and leaves
    // the access token in TokenStore on success.
    suspend fun handleRedirect(redirectUri: Uri): Unit = withContext(Dispatchers.IO) {
        val error = redirectUri.getQueryParameter("error")
        if (error != null) {
            tokenStore.clearPendingAuth()
            throw OAuthException(redirectUri.getQueryParameter("error_description") ?: error)
        }

        val expectedState = tokenStore.pendingState
        val codeVerifier = tokenStore.pendingCodeVerifier
        val returnedState = redirectUri.getQueryParameter("state")
        val code = redirectUri.getQueryParameter("code")
        tokenStore.clearPendingAuth()

        if (code.isNullOrBlank() || codeVerifier.isNullOrBlank()) {
            throw OAuthException("No authorization code received.")
        }
        if (expectedState.isNullOrBlank() || expectedState != returnedState) {
            throw OAuthException("Login response didn't match this login attempt — please try again.")
        }

        val clientId = ensureClientId()
        val body = JSONObject().apply {
            put("grant_type", "authorization_code")
            put("client_id", clientId)
            put("code", code)
            put("redirect_uri", BuildConfig.OAUTH_REDIRECT_URI)
            put("code_verifier", codeVerifier)
        }
        val request = Request.Builder()
            .url("${BuildConfig.APP_BASE_URL}/oauth/token.php")
            .post(body.toString().toRequestBody(JSON_MEDIA_TYPE))
            .build()
        http.newCall(request).execute().use { response ->
            val responseBody = response.body?.string().orEmpty()
            if (!response.isSuccessful) {
                throw OAuthException("Login failed (HTTP ${response.code}): $responseBody")
            }
            val accessToken = JSONObject(responseBody).getString("access_token")
            tokenStore.accessToken = accessToken
        }
    }

    private fun randomUrlSafeString(byteLength: Int): String {
        val bytes = ByteArray(byteLength)
        SecureRandom().nextBytes(bytes)
        return base64UrlEncode(bytes)
    }

    private fun base64UrlEncode(bytes: ByteArray): String =
        Base64.encodeToString(bytes, Base64.NO_WRAP or Base64.URL_SAFE or Base64.NO_PADDING)
}

class OAuthException(message: String) : Exception(message)
