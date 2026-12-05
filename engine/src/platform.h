/* The few OS services the engine uses: a process-wide lock and a monotonic
 * clock. POSIX (Linux, macOS, Android, iOS) uses pthreads and clock_gettime;
 * Windows uses an SRW lock and QueryPerformanceCounter. */
#ifndef PAM_ENGINE_PLATFORM_H
#define PAM_ENGINE_PLATFORM_H

#include <stdint.h>

#if defined(_WIN32)
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>

typedef SRWLOCK pam_lock;
#define PAM_LOCK_INIT SRWLOCK_INIT
static inline void pam_lock_acquire(pam_lock *lock) { AcquireSRWLockExclusive(lock); }
static inline void pam_lock_release(pam_lock *lock) { ReleaseSRWLockExclusive(lock); }

static inline uint64_t pam_monotonic_nanos(void) {
    static LARGE_INTEGER frequency; /* constant after boot: a benign race */
    LARGE_INTEGER counter;
    if (frequency.QuadPart == 0) {
        QueryPerformanceFrequency(&frequency);
    }
    QueryPerformanceCounter(&counter);
    uint64_t ticks = (uint64_t)counter.QuadPart, hz = (uint64_t)frequency.QuadPart;
    return ticks / hz * 1000000000ULL + ticks % hz * 1000000000ULL / hz;
}
#else
#include <pthread.h>
#include <time.h>

typedef pthread_mutex_t pam_lock;
#define PAM_LOCK_INIT PTHREAD_MUTEX_INITIALIZER
static inline void pam_lock_acquire(pam_lock *lock) { pthread_mutex_lock(lock); }
static inline void pam_lock_release(pam_lock *lock) { pthread_mutex_unlock(lock); }

static inline uint64_t pam_monotonic_nanos(void) {
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t)ts.tv_sec * 1000000000ULL + (uint64_t)ts.tv_nsec;
}
#endif

#endif
