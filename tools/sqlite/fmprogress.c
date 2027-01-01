/* Optional POSIX SQLite extension. One bounded read per private PDO connection. */
#define _DARWIN_C_SOURCE
#define _POSIX_C_SOURCE 200809L
#include <sqlite3ext.h>
#ifdef SQLITE_OMIT_LOAD_EXTENSION
#error "Build with extension-enabled SQLite development headers"
#endif
#include <fcntl.h>
#include <string.h>
#include <sys/stat.h>
#include <time.h>
#include <unistd.h>
SQLITE_EXTENSION_INIT1

typedef struct {
    struct timespec deadline;
    int fd;
    int armed;
} Watch;

static int interrupted(void *context) {
    Watch *watch = context;
    struct timespec now;
    struct stat file;
    if (clock_gettime(CLOCK_MONOTONIC, &now) != 0 ||
        now.tv_sec > watch->deadline.tv_sec ||
        (now.tv_sec == watch->deadline.tv_sec && now.tv_nsec >= watch->deadline.tv_nsec)) return 1;
    return watch->fd >= 0 && (fstat(watch->fd, &file) != 0 || file.st_size || !file.st_nlink);
}

static void release(void *context) {
    Watch *watch = context;
    if (watch->fd >= 0) close(watch->fd);
    sqlite3_free(watch);
}

static void arm(sqlite3_context *ctx, int argc, sqlite3_value **argv) {
    (void)argc;
    Watch *watch = sqlite3_user_data(ctx);
    int seconds = sqlite3_value_int(argv[0]);
    if (watch->armed || seconds < 1 || seconds > 1800 ||
        clock_gettime(CLOCK_MONOTONIC, &watch->deadline) != 0) goto invalid;
    if (sqlite3_value_type(argv[1]) != SQLITE_NULL) {
        const char *path = (const char *)sqlite3_value_text(argv[1]);
        const char *name = path ? strrchr(path, '/') : NULL;
        struct stat file;
        if (!name || path[0] != '/' || strncmp(name, "/db-run-", 8) ||
            strlen(name + 8) != 64 || strspn(name + 8, "0123456789abcdef") != 64) goto invalid;
        int fd = open(path, O_RDONLY | O_CLOEXEC | O_NOFOLLOW | O_NONBLOCK);
        if (fd < 0) goto invalid;
        if (fstat(fd, &file) || !S_ISREG(file.st_mode) || file.st_nlink != 1 || file.st_uid != geteuid()) {
            close(fd);
            goto invalid;
        }
        watch->fd = fd;
    }
    watch->deadline.tv_sec += seconds;
    watch->armed = 1;
    sqlite3_progress_handler(sqlite3_context_db_handle(ctx), 10000, interrupted, watch);
    sqlite3_result_int(ctx, 1);
    return;
invalid:
    sqlite3_result_error(ctx, "SQLite read guard unavailable", -1);
}

int sqlite3_fmprogress_init(sqlite3 *db, char **error, const sqlite3_api_routines *api) {
    (void)error;
    SQLITE_EXTENSION_INIT2(api);
    Watch *watch = sqlite3_malloc(sizeof(*watch));
    if (!watch) return SQLITE_NOMEM;
    *watch = (Watch){.fd = -1};
    return sqlite3_create_function_v2(db, "fm_arm_progress", 2, SQLITE_UTF8 | SQLITE_DIRECTONLY,
                                      watch, arm, NULL, NULL, release);
}
