package com.easi7.postpilot.ui

import android.net.Uri
import android.util.Base64
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import coil.compose.AsyncImage

private val PLATFORMS = listOf("linkedin", "facebook", "instagram", "pinterest", "google_business")

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun CreatePostScreen(viewModel: PostPilotViewModel, onDone: () -> Unit, onBack: () -> Unit) {
    val context = LocalContext.current
    val isLoading by viewModel.isLoading.collectAsState()

    var caption by rememberSaveable { mutableStateOf("") }
    var platform by rememberSaveable { mutableStateOf("linkedin") }
    var imageUri by rememberSaveable { mutableStateOf<Uri?>(null) }
    var resultMessage by rememberSaveable { mutableStateOf<String?>(null) }

    val pickImage = rememberLauncherForActivityResult(ActivityResultContracts.GetContent()) { uri ->
        imageUri = uri
    }

    Scaffold(topBar = { TopAppBar(title = { Text("New post") }) }) { padding ->
        Column(
            modifier = Modifier
                .fillMaxSize()
                .padding(padding)
                .padding(16.dp)
                .verticalScroll(rememberScrollState()),
            verticalArrangement = Arrangement.spacedBy(16.dp)
        ) {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                PLATFORMS.forEach { p ->
                    FilterChip(selected = platform == p, onClick = { platform = p }, label = { Text(p) })
                }
            }

            OutlinedTextField(
                value = caption,
                onValueChange = { caption = it },
                label = { Text("Caption") },
                modifier = Modifier.fillMaxWidth(),
                minLines = 4
            )

            OutlinedButton(onClick = { pickImage.launch("image/*") }) {
                Text(if (imageUri == null) "Add an image" else "Change image")
            }
            imageUri?.let { uri ->
                AsyncImage(
                    model = uri,
                    contentDescription = "Selected image",
                    modifier = Modifier.size(120.dp)
                )
            }

            if (caption.isBlank() && imageUri == null) {
                Text(
                    "A plain text post with no image publishes immediately. Adding an image saves it as a draft to review first.",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.secondary
                )
            }

            resultMessage?.let {
                Text(it, style = MaterialTheme.typography.bodyMedium)
            }

            Button(
                enabled = !isLoading && caption.isNotBlank(),
                onClick = {
                    val imageBase64 = imageUri?.let { uri ->
                        runCatching {
                            val bytes = context.contentResolver.openInputStream(uri)?.use { it.readBytes() }
                            val mime = context.contentResolver.getType(uri) ?: "image/jpeg"
                            bytes?.let { "data:$mime;base64," + Base64.encodeToString(it, Base64.NO_WRAP) }
                        }.getOrNull()
                    }
                    viewModel.createPost(caption, platform, imageBase64) { result ->
                        resultMessage = result.message ?: when {
                            result.posted -> "Posted."
                            result.confirmationRequired -> "Saved as a draft — review it, then confirm from the post list."
                            else -> "Something went wrong: ${result.error ?: "unknown error"}"
                        }
                        if (result.posted || result.confirmationRequired) onDone()
                    }
                }
            ) {
                Text("Post")
            }

            if (isLoading) CircularProgressIndicator()
        }
    }
}
