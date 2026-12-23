package com.easi7.postpilot.ui

import android.app.Application
import android.net.Uri
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.viewModelScope
import com.easi7.postpilot.data.ConnectedAccount
import com.easi7.postpilot.data.CreatePostResult
import com.easi7.postpilot.data.McpApiClient
import com.easi7.postpilot.data.McpAuthException
import com.easi7.postpilot.data.OAuthClient
import com.easi7.postpilot.data.Post
import com.easi7.postpilot.data.TokenStore
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch
import okhttp3.OkHttpClient
import org.json.JSONArray
import org.json.JSONObject
import java.util.concurrent.TimeUnit

// One shared ViewModel for the whole app (held at the NavHost level in
// MainActivity) rather than one per screen — every screen here reads
// from and acts on the same logged-in session and post list, and the
// app is small enough that a single source of truth is simpler than
// wiring a separate ViewModel + navigation args per screen.
class PostPilotViewModel(application: Application) : AndroidViewModel(application) {

    private val httpClient = OkHttpClient.Builder()
        .connectTimeout(15, TimeUnit.SECONDS)
        .readTimeout(30, TimeUnit.SECONDS)
        .build()
    private val tokenStore = TokenStore(application)
    private val oauthClient = OAuthClient(httpClient, tokenStore)
    private val apiClient = McpApiClient(httpClient, tokenStore)

    private val _isLoggedIn = MutableStateFlow(tokenStore.isLoggedIn())
    val isLoggedIn: StateFlow<Boolean> = _isLoggedIn.asStateFlow()

    private val _posts = MutableStateFlow<List<Post>>(emptyList())
    val posts: StateFlow<List<Post>> = _posts.asStateFlow()

    private val _accounts = MutableStateFlow<List<ConnectedAccount>>(emptyList())
    val accounts: StateFlow<List<ConnectedAccount>> = _accounts.asStateFlow()

    private val _isLoading = MutableStateFlow(false)
    val isLoading: StateFlow<Boolean> = _isLoading.asStateFlow()

    private val _errorMessage = MutableStateFlow<String?>(null)
    val errorMessage: StateFlow<String?> = _errorMessage.asStateFlow()

    fun clearError() {
        _errorMessage.value = null
    }

    fun startLogin(onReady: (String) -> Unit) {
        viewModelScope.launch {
            runCatching { oauthClient.buildAuthorizationRequest() }
                .onSuccess { onReady(it.url) }
                .onFailure { _errorMessage.value = it.message ?: "Could not start login." }
        }
    }

    fun handleAuthRedirect(uri: Uri) {
        viewModelScope.launch {
            _isLoading.value = true
            runCatching { oauthClient.handleRedirect(uri) }
                .onSuccess {
                    _isLoggedIn.value = true
                    loadPosts()
                    loadAccounts()
                }
                .onFailure { _errorMessage.value = it.message ?: "Login failed." }
            _isLoading.value = false
        }
    }

    fun logout() {
        tokenStore.clearSession()
        _isLoggedIn.value = false
        _posts.value = emptyList()
        _accounts.value = emptyList()
    }

    private fun <T> runAuthed(block: suspend () -> T, onSuccess: (T) -> Unit) {
        viewModelScope.launch {
            _isLoading.value = true
            runCatching { block() }
                .onSuccess(onSuccess)
                .onFailure { error ->
                    if (error is McpAuthException) logout() else _errorMessage.value = error.message
                }
            _isLoading.value = false
        }
    }

    fun loadPosts() = runAuthed({
        val result = apiClient.callTool("list_posts")
        val arr = result.optJSONArray("posts") ?: JSONArray()
        (0 until arr.length()).map { Post.fromJson(arr.getJSONObject(it)) }
    }) { _posts.value = it }

    fun loadAccounts() = runAuthed({
        val result = apiClient.callTool("list_accounts")
        val arr = result.optJSONArray("accounts") ?: JSONArray()
        (0 until arr.length()).map { ConnectedAccount.fromJson(arr.getJSONObject(it)) }
    }) { _accounts.value = it }

    fun createPost(
        caption: String,
        platform: String,
        imageBase64: String?,
        onResult: (CreatePostResult) -> Unit
    ) = runAuthed({
        val args = JSONObject().apply {
            put("caption", caption)
            put("platform", platform)
            if (imageBase64 != null) {
                put("image_base64", JSONArray().put(imageBase64))
            }
        }
        val result = CreatePostResult.fromJson(apiClient.callTool("create_post", args))
        loadPosts()
        result
    }) { onResult(it) }

    fun postNow(postId: Int, onDone: () -> Unit) = runAuthed({
        apiClient.callTool("post_now", JSONObject().put("post_id", postId))
        loadPosts()
    }) { onDone() }

    fun deletePost(postId: Int, onDone: () -> Unit) = runAuthed({
        apiClient.callTool("delete_post", JSONObject().put("post_id", postId))
        loadPosts()
    }) { onDone() }

    fun schedulePost(postId: Int, date: String, time: String, onDone: () -> Unit) = runAuthed({
        apiClient.callTool(
            "update_post",
            JSONObject().put("post_id", postId).put("scheduled_date", date).put("scheduled_time", time)
        )
        loadPosts()
    }) { onDone() }
}
