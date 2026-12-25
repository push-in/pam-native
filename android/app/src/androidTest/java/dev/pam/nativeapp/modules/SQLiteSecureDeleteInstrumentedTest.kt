package dev.pam.nativeapp.modules

import android.database.sqlite.SQLiteDatabase
import android.util.Log
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue
import org.json.JSONArray
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import java.io.File
import java.io.RandomAccessFile
import java.util.concurrent.CountDownLatch
import java.util.concurrent.ExecutorService
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger

/** Deleted text must not stay in the files, and removing it must never cost data. */
@RunWith(AndroidJUnit4::class)
class SQLiteSecureDeleteInstrumentedTest {
    private val context = InstrumentationRegistry.getInstrumentation().targetContext
    private val name = "secure-${System.nanoTime()}.db"
    private val file = File(File(context.filesDir, "pam-databases").apply { mkdirs() }, name)
    private val state = File(File(context.filesDir, "pam-database-state"), name)
    private var module = SQLiteModule(context, IDLE)

    @After
    fun tearDown() {
        module.close()
        listOf("", "-wal", "-shm").forEach { File(file.path + it).delete() }
        state.delete()
    }

    private fun call(method: String, sql: String = "", arguments: String = "[]"): Map<String, WireValue> {
        val done = CountDownLatch(1)
        var status: ModuleResultStatus? = null
        var result = ByteArray(0)
        module.invoke(method, WireMap.encode(mapOf("database" to WireValue.Text(name), "sql" to WireValue.Text(sql), "arguments" to WireValue.Text(arguments)))) { answer, payload ->
            status = answer
            result = payload
            done.countDown()
        }
        assertTrue("$method did not answer", done.await(60, TimeUnit.SECONDS))
        assertEquals(String(result), ModuleResultStatus.SUCCESS, status)
        return if (result.isEmpty()) emptyMap() else WireMap.decode(result)
    }

    private fun value(sql: String): String {
        val row = JSONArray((call("query", sql)["rows"] as WireValue.Text).value).getJSONObject(0)
        return row.get(row.keys().next()).toString()
    }

    private fun compact(): Boolean = (call("compact")["compacted"] as WireValue.Flag).value

    private fun onDisk(text: String, vararg suffixes: String = arrayOf("", "-wal")): Boolean = suffixes.any { suffix ->
        File(file.path + suffix).takeIf(File::exists)?.readBytes()?.toString(Charsets.ISO_8859_1)?.contains(text) == true
    }

    private fun waitForState(expected: String) {
        val limit = System.nanoTime() + 20_000_000_000
        while (!(state.exists() && state.readText() == expected) && System.nanoTime() < limit) Thread.sleep(20)
        assertEquals(expected, state.readText())
    }

    /** A database written before this version: secrets deleted without secure_delete, no state. */
    private fun older(rows: Int = 400) {
        SQLiteDatabase.openOrCreateDatabase(file, null).use { database ->
            database.rawQuery("PRAGMA auto_vacuum=0", null).use { it.moveToFirst() }
            database.execSQL("VACUUM")
            database.rawQuery("PRAGMA secure_delete=OFF", null).use { it.moveToFirst() }
            database.execSQL("CREATE TABLE m (id TEXT PRIMARY KEY, body TEXT)")
            database.beginTransaction()
            repeat(rows) { database.execSQL("INSERT INTO m VALUES (?, ?)", arrayOf("s$it", "OLDSECRET-$it-${"x".repeat(200)}")) }
            repeat(rows) { database.execSQL("INSERT INTO m VALUES (?, ?)", arrayOf("k$it", "kept-$it")) }
            database.setTransactionSuccessful()
            database.endTransaction()
            database.execSQL("DELETE FROM m WHERE id LIKE 's%'")
        }
        assertTrue("the fixture must have a residue", onDisk("OLDSECRET"))
    }

    @Test
    fun deletedTextLeavesTheFileAndTheLog() {
        call("execute", "CREATE TABLE m (id TEXT PRIMARY KEY, body TEXT)")
        assertEquals("1", value("PRAGMA secure_delete"))
        call("executeMany", "INSERT INTO m VALUES (?, ?)", JSONArray(List(300) { JSONArray(listOf("$it", "SECRET-$it-${"y".repeat(300)}")) }).toString())
        val rowid = value("SELECT rowid FROM m WHERE id = '250'")
        call("execute", "DELETE FROM m WHERE CAST(id AS INTEGER) < 200")
        // Without any rebuild: the pages the deletion freed are zeroed.
        value("PRAGMA wal_checkpoint(TRUNCATE)")
        assertFalse(onDisk("SECRET-7-"))
        assertTrue(compact())
        assertFalse(onDisk("SECRET-7-"))
        assertTrue(onDisk("SECRET-250-"))
        assertEquals(0L, File(file.path + "-wal").length())
        assertEquals("100", value("SELECT COUNT(*) FROM m"))
        assertEquals("a rowid the app may have stored", rowid, value("SELECT rowid FROM m WHERE id = '250'"))
    }

    @Test
    fun aDatabaseOfAnOlderVersionIsCleanedOnceWhenIdle() {
        older()
        assertEquals("400", value("SELECT COUNT(*) FROM m"))
        waitForState("clean")
        assertFalse(onDisk("OLDSECRET"))
        assertEquals("400", value("SELECT COUNT(*) FROM m"))
        assertEquals("ok", value("PRAGMA integrity_check"))
        // Clean from now on: another launch does not rebuild it.
        module.close()
        module = SQLiteModule(context, IDLE)
        value("SELECT COUNT(*) FROM m")
        val modified = file.lastModified()
        Thread.sleep(IDLE * 4)
        assertEquals(modified, file.lastModified())
    }

    @Test
    fun theCleaningGivesWayToTheApp() {
        older(rows = 60_000)
        module.close()
        module = SQLiteModule(context, 1)
        var slowest = 0L
        val end = System.nanoTime() + 3_000_000_000
        while (System.nanoTime() < end) {
            val start = System.nanoTime()
            assertEquals("60000", value("SELECT COUNT(*) FROM m"))
            slowest = maxOf(slowest, System.nanoTime() - start)
            Thread.sleep(15)
        }
        Log.i("PamSQLiteBench", "slowest query while cleaning ${slowest / 1_000_000} ms")
        waitForState("clean")
        assertEquals("60000", value("SELECT COUNT(*) FROM m"))
        assertFalse(onDisk("OLDSECRET"))
    }

    @Test
    fun damageFoundByTheRebuildNeverDeletesTheFile() {
        older(rows = 4_000)
        // One page with rows is ruined; the app can still read the others.
        val page = file.readBytes().toString(Charsets.ISO_8859_1).indexOf("kept-2000") / 4096 * 4096L
        assertTrue(page > 0)
        RandomAccessFile(file, "rw").use { it.seek(page); it.write(ByteArray(4096) { 0x55 }) }
        val before = file.length()
        value("SELECT 1")
        assertFalse(compact())
        assertEquals(before, file.length())
        assertEquals("kept-3999", value("SELECT body FROM m WHERE id = 'k3999'"))
    }

    /** Android's executor, unlike the JDK's, can drop queued statements at shutdown. */
    @Test
    fun closingWithAFullQueueLosesNoWrite() {
        older()
        module.close()
        // The one-time cleaning waits far beyond the test: closing must not wait for it.
        module = SQLiteModule(context, 60_000)
        value("SELECT COUNT(*) FROM m")
        val answers = CountDownLatch(500)
        val refused = AtomicInteger()
        repeat(500) {
            module.invoke("execute", WireMap.encode(mapOf(
                "database" to WireValue.Text(name),
                "sql" to WireValue.Text("INSERT INTO m VALUES (?, ?)"),
                "arguments" to WireValue.Text("[\"q$it\",\"queued\"]"),
            ))) { status, _ ->
                if (status != ModuleResultStatus.SUCCESS) refused.incrementAndGet()
                answers.countDown()
            }
        }
        module.close()
        assertTrue("${answers.count} queued writes were never answered", answers.await(20, TimeUnit.SECONDS))
        assertEquals(0, refused.get())
        val executor = SQLiteModule::class.java.getDeclaredField("executor").apply { isAccessible = true }.get(module) as ExecutorService
        assertTrue("the module's thread outlived it", executor.awaitTermination(5, TimeUnit.SECONDS))
        module = SQLiteModule(context, IDLE)
        assertEquals("500", value("SELECT COUNT(*) FROM m WHERE body = 'queued'"))
    }

    @Test
    fun aTableWhoseRowidsWouldChangeIsLeftAlone() {
        call("execute", "CREATE TABLE plain (body TEXT)")
        call("execute", "INSERT INTO plain VALUES ('a'), ('b'), ('c')")
        call("execute", "DELETE FROM plain WHERE body = 'a'")
        assertFalse(compact())
        assertEquals("3", value("SELECT rowid FROM plain WHERE body = 'c'"))
    }

    /** Cost of the pragma on this device; read with `logcat -s PamSQLiteBench`. */
    @Test
    fun writeCost() {
        for (mode in listOf("OFF", "FAST", "ON", "OFF", "FAST", "ON")) {
            val path = File(context.cacheDir, "bench-$name-$mode").path
            SQLiteDatabase.openOrCreateDatabase(path, null).use { database ->
                database.enableWriteAheadLogging()
                database.beginTransactionNonExclusive()
                database.rawQuery("PRAGMA secure_delete=$mode", null).use { it.moveToFirst() }
                database.setTransactionSuccessful()
                database.endTransaction()
                database.execSQL("CREATE TABLE m (id TEXT PRIMARY KEY, body TEXT)")
                fun time(block: () -> Unit): Long = System.nanoTime().let { start -> block(); (System.nanoTime() - start) / 1_000 }
                fun rows(from: Int) {
                    database.beginTransactionNonExclusive()
                    database.compileStatement("INSERT OR REPLACE INTO m VALUES (?, ?)").use { insert ->
                        repeat(10_000) { insert.bindString(1, "${from + it}"); insert.bindString(2, "z".repeat(200)); insert.execute() }
                    }
                    database.setTransactionSuccessful()
                    database.endTransaction()
                }
                val insert = time { rows(0) }
                val replace = time { rows(0) }
                val single = time { repeat(500) { database.execSQL("UPDATE m SET body = ? WHERE id = ?", arrayOf("w".repeat(150), "${it * 17}")) } }
                val delete = time { database.execSQL("DELETE FROM m WHERE CAST(id AS INTEGER) % 2 = 0") }
                val clear = time { database.execSQL("DELETE FROM m WHERE id <> ''") }
                val refill = time { repeat(5) { rows(it * 10_000) } }
                val vacuum = time {
                    database.execSQL("VACUUM")
                    database.rawQuery("PRAGMA wal_checkpoint(TRUNCATE)", null).use { it.moveToFirst() }
                }
                Log.i("PamSQLiteBench", "$mode insert=$insert replace=$replace update500=$single delete=$delete clear=$clear refill=$refill vacuum=$vacuum us, ${File(path).length() / 1_024} KiB")
            }
            listOf("", "-wal", "-shm", "-journal").forEach { File(path + it).delete() }
        }
    }

    private companion object {
        const val IDLE = 100L
    }
}
