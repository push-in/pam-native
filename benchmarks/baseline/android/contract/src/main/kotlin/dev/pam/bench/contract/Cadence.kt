package dev.pam.bench.contract

/**
 * The due time after [deadline] of a timer that ticks every [interval] ms:
 * the first multiple of the interval after [deadline] that is not before
 * [now]. Ticks that came due in between are skipped, as `Timers::every()`
 * does on the PAM side (`packages/native/src/System/Timers.php`).
 */
internal fun nextDeadline(deadline: Long, now: Long, interval: Long): Long {
    val next = deadline + interval
    if (next >= now) return next
    return next + (now - next + interval - 1) / interval * interval
}
