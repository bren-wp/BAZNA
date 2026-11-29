package com.brendigo.bazna.data
import org.json.JSONObject
import org.junit.Assert.*
import org.junit.Test

class PrivateDraftClientTest {
    @Test fun sharedProtocolAndLegacyModeAreSeparate() {
        val payload = JSONObject("""{"schema":1,"mode":"price_draft","rows":[{"id":"sku-a","collection":"products","outlet":"RI-01","naziv":"Proizvod","maloprodajna_cijena":"12,50"}]}""")
            .put("revision", "a".repeat(64))
        assertEquals("sku-a", parsePrivateDraft(payload, false).rows.single().id)
        assertThrows(IllegalArgumentException::class.java) { parsePrivateDraft(payload, true) }
        payload.getJSONArray("rows").put(payload.getJSONArray("rows").getJSONObject(0))
        assertThrows(IllegalArgumentException::class.java) { parsePrivateDraft(payload, false) }
    }
}
