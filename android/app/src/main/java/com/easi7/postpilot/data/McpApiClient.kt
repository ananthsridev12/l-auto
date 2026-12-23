package com.easi7.postpilot.data

import com.easi7.postpilot.BuildConfig
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.util.concurrent.atomic.AtomicInteger

private val JSON_MEDIA_TYPE = "application/json".toMediaType()

// Every data operation in this app (list/create/update/delete a post,
// list accounts, etc.) goes through this one call — the exact same
// JSON-RPC "tools/call" shape includes/mcp_server.php already serves
// the Claude/ChatGPT connector over, just with this app's own OAuth
// token instead of Claude's/ChatGPT's. See includes/mcp_tools.php for
// every tool name/argument this can call — nothing here is a separate,
// app-specific API.
class McpApiClient(private val http: OkHttpClient, private val tokenStore: TokenStore) {

    private val nextId = AtomicInteger(1)

    // Returns the tool's structuredContent on success. Throws
    // McpToolException with the tool's own error message on a
    // business-logic failure (isError:true — a bad argument, a
    // not-found id, etc.), or McpAuthException if the stored token is
    // missing/rejected, which callers use to bounce back to the login
    // screen rather than showing a confusing generic error.
    suspend fun callTool(name: String, arguments: JSONObject = JSONObject()): JSONObject =
        withContext(Dispatchers.IO) {
            val token = tokenStore.accessToken ?: throw McpAuthException("Not logged in.")

            val payload = JSONObject().apply {
                put("jsonrpc", "2.0")
                put("id", nextId.getAndIncrement())
                put("method", "tools/call")
                put("params", JSONObject().apply {
                    put("name", name)
                    put("arguments", arguments)
                })
            }

            val request = Request.Builder()
                .url("${BuildConfig.APP_BASE_URL}/mcp.php")
                .header("Authorization", "Bearer $token")
                .post(payload.toString().toRequestBody(JSON_MEDIA_TYPE))
                .build()

            http.newCall(request).execute().use { response ->
                if (response.code == 401) {
                    throw McpAuthException("Your session is no longer valid — please log in again.")
                }
                val bodyText = response.body?.string().orEmpty()
                if (!response.isSuccessful) {
                    throw McpToolException("Request failed (HTTP ${response.code}).")
                }
                val json = JSONObject(bodyText)
                if (json.has("error")) {
                    throw McpToolException(json.getJSONObject("error").optString("message", "Unknown server error."))
                }
                val result = json.getJSONObject("result")
                if (result.optBoolean("isError", false)) {
                    val message = result.optJSONArray("content")
                        ?.optJSONObject(0)
                        ?.optString("text")
                        ?: "The server rejected this request."
                    throw McpToolException(message)
                }
                result.optJSONObject("structuredContent") ?: JSONObject()
            }
        }
}

open class McpToolException(message: String) : Exception(message)
class McpAuthException(message: String) : McpToolException(message)
