"""FileWatcher des Dev-Servers mit echtem watchdog und Fake-Build.

Ein Änderungsereignis während eines laufenden Builds ergibt genau
einen weiteren Build; Leseereignisse ergeben keinen; mehrere
Ereignisse desselben Speicherns ergeben einen.
"""

import sys
import tempfile
import threading
import time
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "src"))

from cli.py.dev.watchers.file_watcher import FileWatcher  # noqa: E402

INTERVAL = 0.3
# Ruhezeit nach dem letzten erwarteten Build: deutlich länger als
# INTERVAL, damit ein verspäteter Build sichtbar würde.
SETTLE = 2.0


class FakeBuild:
    """Zählt Builds; der erste Build wartet, bis release gesetzt ist."""

    def __init__(self, hold_first=False):
        self.count = 0
        self.started = threading.Event()
        self.release = threading.Event()
        if not hold_first:
            self.release.set()

    def __call__(self):
        self.count += 1
        self.started.set()
        self.release.wait(10)


def wait_for(predicate, timeout=10.0):
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        if predicate():
            return True
        time.sleep(0.05)
    return False


class FileWatcherTest(unittest.TestCase):
    def setUp(self):
        self._dir = tempfile.TemporaryDirectory()
        self.addCleanup(self._dir.cleanup)
        self.dir = Path(self._dir.name)
        self.file = self.dir / "start.yaml"
        self.file.write_text("a\n", encoding="utf-8")

    def watch(self, build):
        watcher = FileWatcher(interval=INTERVAL)
        watcher.schedule_watch(
            str(self.dir), None, build, recursive=True
        )
        watcher.start()

        def stop():
            build.release.set()
            watcher.stop()
            watcher.join()

        self.addCleanup(stop)
        time.sleep(0.3)
        return watcher

    def save(self, text):
        self.file.write_text(text, encoding="utf-8")

    def test_change_during_build_gives_exactly_one_more_build(self):
        build = FakeBuild(hold_first=True)
        self.watch(build)
        self.save("b\n")
        self.assertTrue(build.started.wait(10))
        self.save("c\n")
        self.save("d\n")
        time.sleep(INTERVAL * 3)
        self.assertEqual(1, build.count)
        build.release.set()
        self.assertTrue(wait_for(lambda: build.count == 2))
        time.sleep(SETTLE)
        self.assertEqual(2, build.count)

    def test_events_of_one_save_give_one_build(self):
        build = FakeBuild()
        self.watch(build)
        with self.file.open("w", encoding="utf-8") as handle:
            for line in ["x\n", "y\n", "z\n"]:
                handle.write(line)
                handle.flush()
        self.assertTrue(wait_for(lambda: build.count == 1))
        time.sleep(SETTLE)
        self.assertEqual(1, build.count)

    def test_reading_gives_no_build(self):
        build = FakeBuild()
        self.watch(build)
        for _ in range(3):
            self.file.read_text(encoding="utf-8")
        time.sleep(SETTLE)
        self.assertEqual(0, build.count)

    def test_shared_key_gives_one_build_for_two_places(self):
        build = FakeBuild()
        other = self.dir / "src"
        other.mkdir()
        watcher = FileWatcher(interval=INTERVAL)
        for path in (self.dir / "inhalt", other):
            path.mkdir(exist_ok=True)
            watcher.schedule_watch(
                str(path),
                None,
                lambda: build(),
                recursive=True,
                key="build",
            )
        watcher.start()
        self.addCleanup(lambda: (watcher.stop(), watcher.join()))
        time.sleep(0.3)
        (self.dir / "inhalt/a.yaml").write_text("1", encoding="utf-8")
        (other / "b.ts").write_text("2", encoding="utf-8")
        self.assertTrue(wait_for(lambda: build.count == 1))
        time.sleep(SETTLE)
        self.assertEqual(1, build.count)


if __name__ == "__main__":
    unittest.main()
