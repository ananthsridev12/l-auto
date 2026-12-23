package com.easi7.postpilot.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun PostDetailScreen(viewModel: PostPilotViewModel, postId: Int, onBack: () -> Unit) {
    val posts by viewModel.posts.collectAsState()
    val isLoading by viewModel.isLoading.collectAsState()
    val post = posts.firstOrNull { it.id == postId }

    var showDeleteConfirm by remember { mutableStateOf(false) }
    var scheduleDate by rememberSaveable { mutableStateOf("") }
    var scheduleTime by rememberSaveable { mutableStateOf("09:00") }

    Scaffold(topBar = { TopAppBar(title = { Text("Post #$postId") }) }) { padding ->
        if (post == null) {
            Column(modifier = Modifier.fillMaxSize().padding(padding).padding(24.dp)) {
                Text("This post couldn't be found — it may have been deleted.")
            }
            return@Scaffold
        }

        Column(
            modifier = Modifier.fillMaxSize().padding(padding).padding(16.dp),
            verticalArrangement = Arrangement.spacedBy(16.dp)
        ) {
            Text(post.caption.ifBlank { "(no caption)" }, style = MaterialTheme.typography.bodyLarge)
            Text(
                "${post.platform} · ${post.format} · ${post.status}",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.secondary
            )
            post.scheduledAt?.let { Text("Scheduled for $it") }
            post.postedAt?.let { Text("Posted at $it") }
            post.errorMessage?.let {
                Text("Error: $it", color = MaterialTheme.colorScheme.error)
            }

            if (post.status != "posted") {
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    Button(
                        enabled = !isLoading,
                        onClick = { viewModel.postNow(post.id) { onBack() } }
                    ) {
                        Text("Post now")
                    }
                    OutlinedButton(
                        enabled = !isLoading,
                        onClick = { showDeleteConfirm = true }
                    ) {
                        Text("Delete")
                    }
                }

                Text("Reschedule", style = MaterialTheme.typography.titleSmall)
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(
                        value = scheduleDate,
                        onValueChange = { scheduleDate = it },
                        label = { Text("YYYY-MM-DD") },
                        modifier = Modifier.fillMaxWidth().weight(1f)
                    )
                    OutlinedTextField(
                        value = scheduleTime,
                        onValueChange = { scheduleTime = it },
                        label = { Text("HH:MM") },
                        modifier = Modifier.weight(1f)
                    )
                }
                Button(
                    enabled = !isLoading && scheduleDate.isNotBlank(),
                    onClick = { viewModel.schedulePost(post.id, scheduleDate, scheduleTime) {} }
                ) {
                    Text("Save schedule")
                }
            }

            if (isLoading) CircularProgressIndicator()
        }
    }

    if (showDeleteConfirm && post != null) {
        AlertDialog(
            onDismissRequest = { showDeleteConfirm = false },
            title = { Text("Delete this post?") },
            text = { Text("This can't be undone.") },
            confirmButton = {
                TextButton(onClick = {
                    showDeleteConfirm = false
                    viewModel.deletePost(post.id) { onBack() }
                }) { Text("Delete") }
            },
            dismissButton = {
                TextButton(onClick = { showDeleteConfirm = false }) { Text("Cancel") }
            }
        )
    }
}
