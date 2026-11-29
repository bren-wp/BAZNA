package com.brendigo.bazna.ui

import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.unit.dp
import com.brendigo.bazna.data.*
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.launch

@Composable
internal fun PrivateDraftDialog(site: String, platform: String, onClose: () -> Unit) {
    val scope = rememberCoroutineScope()
    val client = remember(site, platform) { PrivateDraftClient(SiteUrl.parse(site), platform) }
    var username by remember { mutableStateOf("") }
    var credential by remember { mutableStateOf("") }
    var draft by remember { mutableStateOf<PrivatePriceDraft?>(null) }
    var index by remember { mutableIntStateOf(0) }
    var price by remember { mutableStateOf("") }
    var busy by remember { mutableStateOf(false) }
    var message by remember { mutableStateOf("Izmjene ostaju u privatnom nacrtu.") }
    val row = draft?.rows?.getOrNull(index)
    fun invalidate() { draft = null; index = 0; price = "" }
    fun select(i: Int) { index = i; price = draft?.rows?.getOrNull(i)?.price.orEmpty() }
    AlertDialog(
        onDismissRequest = { if (!busy) onClose() },
        title = { Text("Privatna sinkronizacija") },
        text = {
            Column(Modifier.fillMaxWidth().verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(8.dp)) {
                Text(site)
                if (platform == "wordpress") OutlinedTextField(username, {
                    username = it; invalidate()
                }, label = { Text("Korisničko ime") }, enabled = !busy, singleLine = true)
                OutlinedTextField(credential, {
                    credential = it; invalidate()
                }, label = { Text(if (platform == "wordpress") "Aplikacijska lozinka" else "Token sinkronizacije") },
                    enabled = !busy, singleLine = true, visualTransformation = PasswordVisualTransformation())
                Button(enabled = !busy && credential.isNotBlank(), onClick = {
                    invalidate(); busy = true
                    scope.launch {
                        try {
                            draft = client.pull(username, credential)
                            select(0)
                            message = "Učitano stavki: " + (draft?.rows?.size ?: 0)
                        } catch (cancel: CancellationException) { throw cancel }
                        catch (_: Exception) { message = "Nacrt nije učitan. Provjerite pristupne podatke i povezanu platformu." }
                        finally { busy = false }
                    }
                }) { Text("Preuzmi nacrt") }
                if (row != null) {
                    Text(row.name + " · " + row.kind + " · " + row.outlet.ifBlank { "Webshop" } + " · " + row.id)
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        TextButton(enabled = !busy && index > 0, onClick = { select(index - 1) }) { Text("Prethodna") }
                        TextButton(enabled = !busy && index + 1 < (draft?.rows?.size ?: 0),
                            onClick = { select(index + 1) }) { Text("Sljedeća") }
                    }
                    OutlinedTextField(price, { price = it }, label = { Text("Nova cijena (EUR)") },
                        enabled = !busy, singleLine = true)
                }
                Text(message)
                if (busy) LinearProgressIndicator(Modifier.fillMaxWidth())
            }
        },
        confirmButton = {
            TextButton(enabled = !busy && row != null && pricePattern.matches(price), onClick = {
                val selected = row ?: return@TextButton
                val current = draft ?: return@TextButton
                busy = true
                scope.launch {
                    try {
                        client.push(username, credential, current, selected, price)
                        message = "Cijena spremljena u nacrt. Javni cjenik nije objavljen."
                    } catch (cancel: CancellationException) { throw cancel }
                    catch (_: PrivateDraftConflict) { message = "Nacrt je izmijenjen. Preuzmite ga ponovno." }
                    catch (_: Exception) { message = "Spremanje nije potvrđeno. Preuzmite nacrt prije ponavljanja." }
                    finally { invalidate(); busy = false }
                }
            }) { Text("Spremi cijenu") }
        },
        dismissButton = { TextButton(enabled = !busy, onClick = onClose) { Text("Zatvori") } },
    )
}
