package com.easi7.postpilot.data

import org.json.JSONObject

// Deliberately plain data classes, not full Retrofit/serialization
// models — this app talks to a handful of MCP tool calls, each
// already returning a small, stable JSON shape (see
// includes/mcp_tools.php), so a thin manual mapping here is less
// machinery than pulling in a serialization library for it.
data class Post(
    val id: Int,
    val campaignId: String,
    val title: String,
    val caption: String,
    val platform: String,
    val format: String,
    val status: String,
    val scheduledAt: String?,
    val postedAt: String?,
    val errorMessage: String?
) {
    companion object {
        fun fromJson(json: JSONObject): Post = Post(
            id = json.getInt("id"),
            campaignId = json.optString("campaign_id"),
            title = json.optString("title"),
            caption = json.optString("caption"),
            platform = json.optString("platform"),
            format = json.optString("format"),
            status = json.optString("status"),
            scheduledAt = json.optString("scheduled_at").takeIf { it.isNotBlank() && it != "null" },
            postedAt = json.optString("posted_at").takeIf { it.isNotBlank() && it != "null" },
            errorMessage = json.optString("error_message").takeIf { it.isNotBlank() && it != "null" }
        )
    }
}

data class ConnectedAccount(
    val platform: String,
    val accountId: Int,
    val displayName: String
) {
    companion object {
        fun fromJson(json: JSONObject): ConnectedAccount = ConnectedAccount(
            platform = json.optString("platform"),
            accountId = json.optInt("account_id"),
            displayName = json.optString("display_name")
        )
    }
}

// create_post's result shape varies by outcome — a plain text post
// reports posted/error, an image/video/link post reports a draft with
// previews awaiting confirmation. Modeled as one class with the
// unused-per-outcome fields left null rather than a sealed hierarchy,
// since the UI already branches on confirmationRequired either way.
data class CreatePostResult(
    val postId: Int,
    val status: String,
    val posted: Boolean,
    val confirmationRequired: Boolean,
    val previewUrls: List<String>,
    val detectedLink: String?,
    val error: String?,
    val message: String?
) {
    companion object {
        fun fromJson(json: JSONObject): CreatePostResult {
            val previews = mutableListOf<String>()
            json.optJSONArray("preview_urls")?.let { arr ->
                for (i in 0 until arr.length()) previews.add(arr.getString(i))
            }
            return CreatePostResult(
                postId = json.optInt("post_id"),
                status = json.optString("status"),
                posted = json.optBoolean("posted", false),
                confirmationRequired = json.optBoolean("confirmation_required", false),
                previewUrls = previews,
                detectedLink = json.optString("detected_link").takeIf { it.isNotBlank() && it != "null" },
                error = json.optString("error").takeIf { it.isNotBlank() && it != "null" },
                message = json.optString("message").takeIf { it.isNotBlank() }
            )
        }
    }
}
