package com.brendigo.bazna.data

import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.Credentials
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.io.ByteArrayOutputStream
import java.io.IOException
import java.net.Proxy
import java.util.concurrent.TimeUnit

internal data class PrivatePriceRow(val id: String, val kind: String, val outlet: String,
    val name: String, val price: String)
internal data class PrivatePriceDraft(val revision: String, val rows: List<PrivatePriceRow>)
internal class PrivateDraftConflict : IOException("Nacrt je izmijenjen.")

internal class PrivateDraftClient(private val site: SiteUrl, private val platform: String) {
    private val wp = platform == "wordpress"
    init { require(platform in setOf("wordpress", "web", "joomla", "drupal")) }
    private val client = OkHttpClient.Builder().dns(PublicDns).proxy(Proxy.NO_PROXY)
        .followRedirects(false).followSslRedirects(false).retryOnConnectionFailure(false)
        .connectTimeout(8, TimeUnit.SECONDS).callTimeout(20, TimeUnit.SECONDS).build()

    suspend fun pull(username: String, credential: String): PrivatePriceDraft =
        withContext(Dispatchers.IO) { parsePrivateDraft(exchange(username, credential, null), wp) }

    suspend fun push(username: String, credential: String, draft: PrivatePriceDraft,
        row: PrivatePriceRow, price: String) = withContext(Dispatchers.IO) {
        require(row in draft.rows && revisionPattern.matches(draft.revision))
        require(pricePattern.matches(price))
        val body = JSONObject().put("expected_revision", draft.revision).put("id", row.id)
        if (wp) {
            body.put("operation", "upsert").put("row", JSONObject()
                .put("naziv", row.name).put("cijena_redovna", price.replace(',', '.')))
        } else {
            body.put("operation", "update_price").put("collection", row.kind)
                .put("outlet", row.outlet).put("maloprodajna_cijena", price.replace(',', '.'))
        }
        val result = exchange(username, credential, body)
        require(result.opt("ok") == true && result.opt("published") == false &&
            result.opt("schema") == 1 && revisionPattern.matches(result.optString("revision"))) {
            "Poslužitelj nije potvrdio privatno spremanje."
        }
    }

    private fun exchange(username: String, credential: String, body: JSONObject?): JSONObject {
        val auth = if (wp) {
            require(username.isNotBlank() && username.length <= 128 &&
                username.none { it == ':' || it.isISOControl() } &&
                credential.isNotBlank() && credential.length <= 128 && credential.none(Char::isISOControl))
            Credentials.basic(username, credential, Charsets.UTF_8)
        } else {
            require(revisionPattern.matches(credential))
            "Bearer " + credential
        }
        val endpoint = site.endpoint(if (wp) "wp-json/brendigo-bazna/v1/sync/draft" else "bazna/v1/sync/draft")
        val request = Request.Builder().url(site.approved(endpoint.toASCIIString()).toASCIIString())
            .header("Authorization", auth).header("Cache-Control", "no-store")
            .header("Accept", "application/json")
        if (body == null) request.get() else request.post(body.toString().toRequestBody("application/json".toMediaType()))
        client.newCall(request.build()).execute().use { response ->
            if (response.code == 409) throw PrivateDraftConflict()
            if (response.code != 200) throw IOException("Privatni zahtjev nije uspio.")
            val source = response.body ?: throw IOException("Nedostaje odgovor.")
            val output = ByteArrayOutputStream()
            source.byteStream().use { stream ->
                val buffer = ByteArray(8192)
                while (true) {
                    val count = stream.read(buffer)
                    if (count < 0) break
                    if (output.size() + count > 1048576) throw IOException("Odgovor je prevelik.")
                    output.write(buffer, 0, count)
                }
            }
            return JSONObject(output.toString("UTF-8"))
        }
    }
}

private val revisionPattern = Regex("[a-f0-9]{64}")
internal val pricePattern = Regex("[0-9]{1,9}([,.][0-9]{1,2})?")

internal fun parsePrivateDraft(json: JSONObject, wp: Boolean): PrivatePriceDraft {
    require(json.opt("schema") == 1 && json.optString("mode") == if (wp) "standalone_draft" else "price_draft")
    val revision = json.getString("revision")
    require(revisionPattern.matches(revision))
    val rows = json.getJSONArray("rows")
    require(rows.length() <= 5000)
    val identities = mutableSetOf<Triple<String,String,String>>()
    val result = (0 until rows.length()).map { i ->
        val row = rows.getJSONObject(i)
        val id = row.getString("id")
        val kind = row.getString(if (wp) "vrsta" else "collection")
        val outlet = row.getString(if (wp) "poslovnica" else "outlet")
        val name = row.getString("naziv")
        val price = row.getString(if (wp) "cijena_redovna" else "maloprodajna_cijena")
        require(if (wp) Regex("[1-9][0-9]{0,11}").matches(id) else id.length in 1..800 &&
            kind in setOf("products", "services"))
        require(Regex("[A-Za-z0-9-]{0,64}").matches(outlet) && name.isNotBlank() && name.length <= 240 &&
            price.length <= 32 && identities.add(if (wp) Triple("", id, "") else Triple(kind, id, outlet)))
        PrivatePriceRow(id, kind, outlet, name, price)
    }
    return PrivatePriceDraft(revision, result)
}
