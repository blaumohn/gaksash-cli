import logging
import os
import threading
import time

from watchdog.events import PatternMatchingEventHandler

logger = logging.getLogger(__name__)

# Ereignisse, die eine Datei ändern; opened und closed_no_write (Lesen,
# etwa durch den Build selbst) lösen nichts aus.
CHANGE_EVENTS = frozenset({"created", "modified", "deleted", "moved"})


class ThrottledRunner:
    """Führt vorgemerkte Aktionen entprellt in einem eigenen Thread aus.

    Ein Änderungsereignis merkt seine Aktion vor. Erst wenn interval
    Sekunden lang kein weiteres Ereignis kam, läuft jede vorgemerkte
    Aktion genau einmal: mehrere Ereignisse desselben Speicherns ergeben
    einen Lauf. Ein Ereignis während eines Laufs merkt die Aktion erneut
    vor und ergibt danach genau einen weiteren Lauf; es geht nicht
    verloren. Aktionen laufen nacheinander, nie gleichzeitig.
    """

    def __init__(self, interval):
        self._interval = interval
        self._cond = threading.Condition()
        self._pending = {}
        self._last_event = float("-inf")
        self._stopped = False
        self._thread = None

    def handler(self, key, action):
        """on_any_event für watchdog: merkt action unter key vor."""

        def on_event(event):
            if event.event_type in CHANGE_EVENTS:
                self.notify(key, action)

        return on_event

    def notify(self, key, action):
        with self._cond:
            self._pending[key] = action
            self._last_event = time.monotonic()
            self._cond.notify_all()

    def start(self):
        if self._thread is None:
            self._thread = threading.Thread(
                target=self._run, name="dev-rebuild", daemon=True
            )
            self._thread.start()

    def stop(self):
        with self._cond:
            self._stopped = True
            self._cond.notify_all()

    def join(self, timeout=5):
        if self._thread is not None:
            self._thread.join(timeout=timeout)

    def _run(self):
        while True:
            actions = self._next_actions()
            if actions is None:
                return
            for action in actions:
                try:
                    action()
                except Exception:
                    logger.exception("Neubau nach Änderung gescheitert")

    def _next_actions(self):
        """Wartet auf Vormerkungen und Ruhe; None nach stop()."""
        with self._cond:
            while not self._pending and not self._stopped:
                self._cond.wait()
            while not self._stopped:
                quiet = self._last_event + self._interval
                remaining = quiet - time.monotonic()
                if remaining <= 0:
                    break
                self._cond.wait(remaining)
            if self._stopped:
                return None
            actions = list(self._pending.values())
            self._pending.clear()
            return actions


class FileWatcher:
    def __init__(self, interval=0.5):
        self._observer = None
        self._runner = ThrottledRunner(interval)

    def start(self):
        self._ensure_observer()
        self._runner.start()
        self._observer.start()

    def stop(self):
        self._runner.stop()
        if not self._observer:
            return
        self._observer.stop()

    def join(self, timeout=5):
        self._runner.join(timeout=timeout)
        if not self._observer:
            return
        self._observer.join(timeout=timeout)

    def schedule_watch(
        self, watch_path, patterns, action, recursive=False, key=None
    ):
        """Beobachtet watch_path; Ereignisse merken action vor.

        Beobachtungen mit gleichem key (Vorgabe: action) teilen sich
        eine Vormerkung: eine Änderung an mehreren Stellen ergibt einen
        Lauf.
        """
        if not watch_path or not os.path.exists(watch_path):
            return
        self._ensure_observer()
        handler = PatternMatchingEventHandler(
            patterns=patterns, ignore_directories=True
        )
        handler.on_any_event = self._runner.handler(
            action if key is None else key, action
        )
        self._observer.schedule(
            handler, watch_path, recursive=recursive
        )

    def _ensure_observer(self):
        if self._observer is None:
            from watchdog.observers import Observer as WatchdogObserver

            self._observer = WatchdogObserver()
