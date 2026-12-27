package dev.pam.nativeapp.modules

import android.annotation.SuppressLint
import android.content.Context
import android.database.Cursor
import android.database.DefaultDatabaseErrorHandler
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteStatement
import android.os.CancellationSignal
import android.os.OperationCanceledException
import android.util.Log
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.util.concurrent.ScheduledFuture
import java.util.concurrent.ScheduledThreadPoolExecutor
import java.util.concurrent.TimeUnit

internal class SQLiteModule(
    private val context: Context,
    private val cleaningIdleMillis: Long = 5_000,
) : NativeModule, AutoCloseable {
    private data class TransactionStatement(
        val sql: String,
        val argumentSets: List<Array<Any?>>,
    )

    private enum class Compaction { DONE, SKIPPED, INTERRUPTED, FAILED }

    /**
     * Keeps its default policy of running delayed tasks after shutdown():
     * without it Android discards the whole queue, statements included.
     */
    private val executor = ScheduledThreadPoolExecutor(1).apply { removeOnCancelPolicy = true }
    private val databases = mutableMapOf<String, SQLiteDatabase>()

    /** Databases an older version wrote, waiting for an idle moment; executor thread only. */
    private val uncleaned = linkedSetOf<String>()
    private var nextCleaning: ScheduledFuture<*>? = null
    private var compacting = false
    @Volatile private var lastRequest = System.nanoTime()
    @Volatile private var cleaning: CancellationSignal? = null

    override fun invoke(method: String, payload: ByteArray, completion: ModuleCompletion) {
        // The one-time cleaning always gives way to the app.
        lastRequest = System.nanoTime()
        cleaning?.cancel()
        executor.execute {
            runCatching {
                val values = WireMap.decode(payload)
                val name = values.requiredText("database")
                val database = open(name)
                if (method == "compact") {
                    val done = compactNow(name, database)
                    completion.complete(
                        ModuleResultStatus.SUCCESS,
                        WireMap.encode(mapOf("compacted" to WireValue.Flag(done))),
                    )
                    return@execute
                }
                val sql = values.requiredText("sql")
                when (method) {
                    "execute" -> {
                        val arguments = decodeArguments(values.requiredText("arguments"))
                        database.execSQL(sql, arguments)
                        completion.complete(ModuleResultStatus.SUCCESS, ByteArray(0))
                    }
                    "query" -> {
                        val arguments = decodeArguments(values.requiredText("arguments"))
                        val rows = database.rawQuery(sql, arguments.map(::stringArgument).toTypedArray())
                            .use(::encodeRows)
                        val json = rows.toString()
                        val bytes = json.toByteArray(Charsets.UTF_8).size
                        require(bytes <= MAX_RESULT_BYTES) {
                            "Native module value is too large: SQLite query result is $bytes bytes " +
                                "(limit $MAX_RESULT_BYTES); page it with LIMIT/OFFSET or select fewer columns"
                        }
                        completion.complete(
                            ModuleResultStatus.SUCCESS,
                            WireMap.encode(mapOf("rows" to WireValue.Text(json))),
                        )
                    }
                    "executeMany" -> {
                        executeMany(
                            database,
                            sql,
                            decodeArgumentSets(values.requiredText("arguments")),
                        )
                        completion.complete(ModuleResultStatus.SUCCESS, ByteArray(0))
                    }
                    "transaction" -> {
                        executeTransaction(
                            database,
                            decodeStatements(values.requiredText("arguments")),
                        )
                        completion.complete(ModuleResultStatus.SUCCESS, ByteArray(0))
                    }
                    else -> error("Unknown SQLite method $method")
                }
            }.onFailure { error ->
                completion.complete(
                    ModuleResultStatus.FAILURE,
                    (error.message ?: "SQLite operation failed").toByteArray(),
                )
            }
        }
    }

    private fun open(name: String): SQLiteDatabase =
        databases.getOrPut(name) {
            val root = File(context.filesDir, "pam-databases").apply { mkdirs() }
            val file = File(root, name)
            val existed = file.length() > 0
            // A rebuild reads every page: damage it finds must not make Android delete a file the app can still read.
            SQLiteDatabase.openOrCreateDatabase(file.path, null) { damaged ->
                if (!compacting) DefaultDatabaseErrorHandler().onCorruption(damaged)
            }.apply {
                enableWriteAheadLogging()
                setForeignKeyConstraintsEnabled(true)
                pragma(this, "synchronous=NORMAL")
                pragma(this, "busy_timeout=5000")
                pragma(this, "temp_store=MEMORY")
                secureDelete(this)
                if (!existed) {
                    writeState(name, CLEAN)
                } else if (readState(name).let { it != CLEAN && (it.toIntOrNull() ?: 0) < MAX_ATTEMPTS }) {
                    uncleaned += name
                    scheduleCleaning(cleaningIdleMillis)
                }
            }
        }

    /**
     * Deleted text is overwritten with zeros instead of staying in free space.
     * The setting belongs to one connection of the pool, and only a
     * transaction is sure to run on the one that writes.
     */
    private fun secureDelete(database: SQLiteDatabase) {
        runCatching {
            database.beginTransactionNonExclusive()
            try {
                pragma(database, "secure_delete=ON")
                database.setTransactionSuccessful()
            } finally {
                database.endTransaction()
            }
        }.onFailure { Log.w(TAG, "secure_delete is unavailable", it) }
    }

    /** `compact`: true only when nothing deleted is left in the file or its log. Never fails and never loses data. */
    private fun compactNow(name: String, database: SQLiteDatabase): Boolean {
        // Until it finishes the database counts as uncleaned, so the next launch retries a killed or refused one.
        writeState(name, "0")
        val done = compact(database, null) == Compaction.DONE
        if (done) {
            uncleaned -= name
            writeState(name, CLEAN)
        }
        return done
    }

    private fun compact(database: SQLiteDatabase, signal: CancellationSignal?): Compaction {
        compacting = true
        return try {
            checkpoint(database)
            if (!canRebuild(database)) {
                Compaction.SKIPPED
            } else {
                if (signal == null) {
                    database.execSQL("VACUUM")
                } else {
                    database.rawQuery("VACUUM", null, signal).use(Cursor::moveToFirst)
                }
                if (checkpoint(database)) Compaction.DONE else Compaction.FAILED
            }
        } catch (_: OperationCanceledException) {
            Compaction.INTERRUPTED
        } catch (error: Exception) {
            // SQLite rolled the rebuild back: the database is what it was.
            Log.w(TAG, "SQLite compaction failed", error)
            Compaction.FAILED
        } finally {
            // A rebuild that stopped halfway leaves its pages in the log.
            runCatching { checkpoint(database) }
            compacting = false
        }
    }

    /** Moves the log into the database and empties it; false when a reader is in the way. */
    private fun checkpoint(database: SQLiteDatabase): Boolean =
        database.rawQuery("PRAGMA wal_checkpoint(TRUNCATE)", null).use { it.moveToFirst() && it.getInt(0) == 0 }

    /** VACUUM rebuilds the live data in memory and writes it to the log first. */
    // SQLite allocates by itself, so space the system could free from other apps' caches does not count.
    @SuppressLint("UsableSpace")
    private fun canRebuild(database: SQLiteDatabase): Boolean {
        val live = (number(database, "page_count") - number(database, "freelist_count")) * number(database, "page_size")
        return live <= MAX_REBUILD_BYTES &&
            File(database.path).usableSpace > live * 2 + SPARE_BYTES &&
            keepsRowIds(database)
    }

    private fun number(database: SQLiteDatabase, pragma: String): Long =
        database.rawQuery("PRAGMA $pragma", null).use { if (it.moveToFirst()) it.getLong(0) else 0 }

    /** VACUUM renumbers the rowids of a table without an INTEGER PRIMARY KEY or an index, and the app may have stored them. */
    private fun keepsRowIds(database: SQLiteDatabase): Boolean =
        database.rawQuery("SELECT name FROM sqlite_master WHERE type = 'table' AND rootpage > 0 AND name <> 'android_metadata' AND name NOT LIKE 'sqlite~_%' ESCAPE '~'", null).use { tables ->
            while (tables.moveToNext()) {
                val table = "\"" + tables.getString(0).replace("\"", "\"\"") + "\""
                val indexed = database.rawQuery("PRAGMA index_list($table)", null).use { it.count > 0 }
                val aliased = database.rawQuery("PRAGMA table_info($table)", null).use { columns ->
                    val type = columns.getColumnIndexOrThrow("type")
                    val key = columns.getColumnIndexOrThrow("pk")
                    generateSequence { if (columns.moveToNext()) columns.getInt(key) > 0 && columns.getString(type).equals("INTEGER", ignoreCase = true) else null }.any { it }
                }
                if (!indexed && !aliased) return false
            }
            true
        }

    private fun scheduleCleaning(delayMillis: Long) {
        if (nextCleaning != null) return
        // Refused while closing: the next launch cleans, and the statement that opened the database goes on.
        nextCleaning = runCatching { executor.schedule(::cleanWhenIdle, delayMillis, TimeUnit.MILLISECONDS) }.getOrNull()
    }

    /** Once per database after the update that brought secure_delete: what was deleted before it is still in the file. */
    private fun cleanWhenIdle() {
        nextCleaning = null
        val request = lastRequest
        val wait = cleaningIdleMillis - TimeUnit.NANOSECONDS.toMillis(System.nanoTime() - request)
        if (wait > 0) return scheduleCleaning(wait)
        val name = uncleaned.firstOrNull() ?: return
        val database = databases[name] ?: return
        val attempts = readState(name).toIntOrNull() ?: 0
        // Counted before it starts: one that kills the process does not run forever.
        writeState(name, "${attempts + 1}")
        val signal = CancellationSignal()
        cleaning = signal
        if (lastRequest != request) signal.cancel()
        val outcome = compact(database, signal)
        cleaning = null
        when (outcome) {
            Compaction.DONE -> writeState(name, CLEAN)
            Compaction.SKIPPED, Compaction.INTERRUPTED -> writeState(name, "$attempts")
            Compaction.FAILED -> Unit
        }
        if (outcome != Compaction.INTERRUPTED) uncleaned -= name
        if (uncleaned.isNotEmpty()) scheduleCleaning(cleaningIdleMillis)
    }

    /** `clean`, or how many cleanings were tried; nothing for a database of an older version. */
    private fun stateFile(name: String) = File(File(context.filesDir, "pam-database-state"), name)

    private fun readState(name: String): String =
        runCatching { stateFile(name).readText() }.getOrDefault("")

    private fun writeState(name: String, state: String) {
        runCatching {
            stateFile(name).apply { parentFile?.mkdirs() }.writeText(state)
        }.onFailure { Log.w(TAG, "SQLite cleaning state was not saved", it) }
    }

    private fun pragma(database: SQLiteDatabase, expression: String) {
        database.rawQuery("PRAGMA $expression", emptyArray()).use { cursor ->
            cursor.moveToFirst()
        }
    }

    private fun decodeArguments(value: String): Array<Any?> {
        val array = JSONArray(value)
        return Array(array.length()) { index ->
            when (val item = array.opt(index)) {
                JSONObject.NULL -> null
                is Boolean -> if (item) 1L else 0L
                is String, is Number -> item
                else -> error("SQLite arguments must be scalar")
            }
        }
    }

    private fun decodeArgumentSets(value: String): List<Array<Any?>> {
        val batches = JSONArray(value)
        require(batches.length() in 1..MAX_BATCH_ROWS) {
            "SQLite executeMany requires between 1 and 10000 argument sets"
        }
        return List(batches.length()) { index ->
            decodeArguments(batches.getJSONArray(index).toString())
        }
    }

    private fun executeMany(
        database: SQLiteDatabase,
        sql: String,
        argumentSets: List<Array<Any?>>,
    ) {
        val statement = database.compileStatement(sql)
        database.beginTransactionNonExclusive()
        try {
            argumentSets.forEach { arguments ->
                statement.clearBindings()
                bind(arguments, statement)
                statement.execute()
            }
            database.setTransactionSuccessful()
        } finally {
            database.endTransaction()
            statement.close()
        }
    }

    private fun decodeStatements(value: String): List<TransactionStatement> {
        val statements = JSONArray(value)
        require(statements.length() in 1..MAX_BATCH_ROWS) {
            "SQLite transaction requires between 1 and 10000 statements"
        }
        return List(statements.length()) { index ->
            val statement = statements.getJSONObject(index)
            val sql = statement.getString("sql")
            require(sql.isNotEmpty() && sql.toByteArray().size <= MAX_SQL_BYTES) {
                "Invalid SQLite transaction SQL statement"
            }
            val argumentSets = if (statement.has("argumentSets")) {
                decodeArgumentSets(statement.getJSONArray("argumentSets").toString())
            } else {
                listOf(decodeArguments(statement.getJSONArray("arguments").toString()))
            }
            TransactionStatement(sql, argumentSets)
        }
    }

    private fun executeTransaction(
        database: SQLiteDatabase,
        statements: List<TransactionStatement>,
    ) {
        database.beginTransactionNonExclusive()
        try {
            statements.forEach { transactionStatement ->
                database.compileStatement(transactionStatement.sql).use { statement ->
                    transactionStatement.argumentSets.forEach { arguments ->
                        statement.clearBindings()
                        bind(arguments, statement)
                        statement.execute()
                    }
                }
            }
            database.setTransactionSuccessful()
        } finally {
            database.endTransaction()
        }
    }

    private fun bind(arguments: Array<Any?>, statement: SQLiteStatement) {
        arguments.forEachIndexed { offset, value ->
            val index = offset + 1
            when (value) {
                null -> statement.bindNull(index)
                is Boolean -> statement.bindLong(index, if (value) 1L else 0L)
                is Byte, is Short, is Int, is Long ->
                    statement.bindLong(index, (value as Number).toLong())
                is Float, is Double -> statement.bindDouble(index, (value as Number).toDouble())
                is String -> statement.bindString(index, value)
                else -> error("SQLite arguments must be scalar")
            }
        }
    }

    private fun stringArgument(value: Any?): String =
        when (value) {
            null -> ""
            is Boolean -> if (value) "1" else "0"
            else -> value.toString()
        }

    private fun encodeRows(cursor: Cursor): JSONArray =
        JSONArray().apply {
            while (cursor.moveToNext()) {
                require(length() < MAX_QUERY_ROWS) {
                    "SQLite query exceeded the 1000-row bridge limit; paginate the query"
                }
                require(cursor.columnCount <= MAX_QUERY_COLUMNS) {
                    "SQLite query exceeded the 256-column bridge limit"
                }
                put(JSONObject().apply {
                    repeat(cursor.columnCount) { index ->
                        put(
                            cursor.getColumnName(index),
                            when (cursor.getType(index)) {
                                Cursor.FIELD_TYPE_NULL -> JSONObject.NULL
                                Cursor.FIELD_TYPE_INTEGER -> cursor.getLong(index)
                                Cursor.FIELD_TYPE_FLOAT -> cursor.getDouble(index)
                                Cursor.FIELD_TYPE_BLOB ->
                                    android.util.Base64.encodeToString(cursor.getBlob(index), android.util.Base64.NO_WRAP)
                                else -> cursor.getString(index)
                            },
                        )
                    }
                })
            }
        }

    override fun close() {
        cleaning?.cancel()
        // On the module's thread, after what is already queued and never under a running statement.
        runCatching {
            executor.execute {
                uncleaned.clear()
                nextCleaning?.cancel(false)
                databases.values.forEach(SQLiteDatabase::close)
                databases.clear()
            }
        }
        executor.shutdown()
    }

    private fun Map<String, WireValue>.requiredText(key: String): String =
        (this[key] as? WireValue.Text)?.value ?: error("Missing text field $key")

    private companion object {
        const val TAG = "PamSQLite"
        const val CLEAN = "clean"
        const val MAX_ATTEMPTS = 3
        const val MAX_REBUILD_BYTES = 64L * 1_024 * 1_024
        const val SPARE_BYTES = 16L * 1_024 * 1_024
        const val MAX_QUERY_ROWS = 1_000
        const val MAX_QUERY_COLUMNS = 256
        const val MAX_BATCH_ROWS = 10_000
        const val MAX_SQL_BYTES = 1_048_576
        /** One MiB bridge payload minus the `rows` envelope. */
        const val MAX_RESULT_BYTES = 1_048_576 - 64
    }
}
