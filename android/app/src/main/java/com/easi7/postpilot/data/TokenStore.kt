package com.easi7.postpilot.data

import android.content.Context
import android.content.SharedPreferences
import androidx.security.crypto.EncryptedSharedPreferences
import androidx.security.crypto.MasterKey

// The OAuth access token is this app's entire login — holding it is
// equivalent to holding the user's session, so it's stored in
// EncryptedSharedPreferences (backed by the Android Keystore) rather
// than a plain preferences file. oauthClientId is cached here too so
// the app only performs Dynamic Client Registration (RFC 7591) once
// per install rather than registering a brand new OAuth client with
// the server on every login. codeVerifier/authState are only ever
// written transiently, for the few seconds between launching the
// Custom Tab and the app resuming to handle its redirect — SharedPreferences
// rather than an in-memory field because the OS is free to kill this
// process entirely while the Custom Tab has focus.
class TokenStore(context: Context) {

    private val prefs: SharedPreferences = run {
        val masterKey = MasterKey.Builder(context)
            .setKeyScheme(MasterKey.KeyScheme.AES256_GCM)
            .build()
        EncryptedSharedPreferences.create(
            context,
            "postpilot_secure_prefs",
            masterKey,
            EncryptedSharedPreferences.PrefKeyEncryptionScheme.AES256_SIV,
            EncryptedSharedPreferences.PrefValueEncryptionScheme.AES256_GCM
        )
    }

    var accessToken: String?
        get() = prefs.getString(KEY_ACCESS_TOKEN, null)
        set(value) = prefs.edit().putString(KEY_ACCESS_TOKEN, value).apply()

    var oauthClientId: String?
        get() = prefs.getString(KEY_CLIENT_ID, null)
        set(value) = prefs.edit().putString(KEY_CLIENT_ID, value).apply()

    var pendingCodeVerifier: String?
        get() = prefs.getString(KEY_CODE_VERIFIER, null)
        set(value) = prefs.edit().putString(KEY_CODE_VERIFIER, value).apply()

    var pendingState: String?
        get() = prefs.getString(KEY_STATE, null)
        set(value) = prefs.edit().putString(KEY_STATE, value).apply()

    fun isLoggedIn(): Boolean = !accessToken.isNullOrBlank()

    fun clearSession() {
        // Deliberately keeps oauthClientId — this app's registration
        // with the server stays valid across a logout/login cycle, only
        // the per-user access token needs to go.
        prefs.edit().remove(KEY_ACCESS_TOKEN).apply()
    }

    fun clearPendingAuth() {
        prefs.edit().remove(KEY_CODE_VERIFIER).remove(KEY_STATE).apply()
    }

    companion object {
        private const val KEY_ACCESS_TOKEN = "access_token"
        private const val KEY_CLIENT_ID = "oauth_client_id"
        private const val KEY_CODE_VERIFIER = "pending_code_verifier"
        private const val KEY_STATE = "pending_state"
    }
}
