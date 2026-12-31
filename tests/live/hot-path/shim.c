/*
 * The clock and the random numbers of a replayed PHP process, both read from
 * the 16-byte file P202_SHIM names: a Unix time and a seed, native 64-bit.
 * replay.php writes the same two to the base's file and the candidate's
 * before each request, so both trees see one second and draw one stream.
 * Monotonic clocks are left alone. Linux only (LD_PRELOAD).
 */
#define _GNU_SOURCE
#include <dlfcn.h>
#include <fcntl.h>
#include <stdarg.h>
#include <stdint.h>
#include <stdlib.h>
#include <sys/mman.h>
#include <sys/random.h>
#include <sys/syscall.h>
#include <sys/time.h>
#include <time.h>
#include <unistd.h>

static volatile uint64_t *shared;

__attribute__((constructor)) static void p202_shim_open(void)
{
    const char *path = getenv("P202_SHIM");
    int fd = path ? open(path, O_RDONLY | O_CLOEXEC) : -1;
    void *map = fd < 0 ? MAP_FAILED : mmap(NULL, 16, PROT_READ, MAP_SHARED, fd, 0);
    if (map == MAP_FAILED) {
        static const char said[] = "hot-path shim: cannot read the file P202_SHIM names\n";
        (void) !write(2, said, sizeof said - 1);
        _exit(70);
    }
    shared = map;
}

time_t time(time_t *out)
{
    time_t now = (time_t) shared[0];
    if (out) *out = now;
    return now;
}

int gettimeofday(struct timeval *restrict tv, void *restrict tz)
{
    (void) tz;
    tv->tv_sec = (time_t) shared[0];
    tv->tv_usec = 0;
    return 0;
}

int clock_gettime(clockid_t id, struct timespec *ts)
{
    if (id != CLOCK_REALTIME && id != CLOCK_REALTIME_COARSE) {
        return (int) syscall(SYS_clock_gettime, id, ts);
    }
    ts->tv_sec = (time_t) shared[0];
    ts->tv_nsec = 0;
    return 0;
}

static long draw(unsigned char *out, size_t size)
{
    static uint64_t seed, state;
    static int started;
    if (!started || seed != shared[1]) {
        started = 1;
        state = seed = shared[1];
    }
    for (size_t i = 0; i < size; i++) {
        uint64_t z = (state += 0x9E3779B97F4A7C15ull);
        z = (z ^ (z >> 30)) * 0xBF58476D1CE4E5B9ull;
        z = (z ^ (z >> 27)) * 0x94D049BB133111EBull;
        out[i] = (unsigned char) (z >> 56);
    }
    return (long) size;
}

ssize_t getrandom(void *out, size_t size, unsigned flags)
{
    (void) flags;
    return draw(out, size);
}

/* PHP calls getrandom through syscall(). */
long syscall(long number, ...)
{
    static long (*real)(long, ...);
    long a[6];
    va_list args;
    va_start(args, number);
    for (int i = 0; i < 6; i++) a[i] = va_arg(args, long);
    va_end(args);
    if (number == SYS_getrandom) return draw((unsigned char *) a[0], (size_t) a[1]);
    if (!real) real = (long (*)(long, ...)) dlsym(RTLD_NEXT, "syscall");
    return real(number, a[0], a[1], a[2], a[3], a[4], a[5]);
}
