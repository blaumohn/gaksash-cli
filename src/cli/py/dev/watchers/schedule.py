import logging
import os

from . import twig

logger = logging.getLogger(__name__)


def schedule_content(observer, root_path, content_path, build_fn):
    """Ganzer Inhaltsordner rekursiv, jede Datei löst den Build aus."""
    if content_path and os.path.isdir(content_path):
        observer.schedule_watch(
            content_path,
            None,
            lambda: build_fn(root_path),
            recursive=True,
            key=(build_fn, root_path),
        )
        print(f"Inhalt-Watch aktiv: {content_path}", flush=True)
        return
    print("Inhalt-Watch deaktiviert (CONTENT_PATH setzen).", flush=True)


def schedule_twig(observer, root_path, template_root, build_fn):
    if not twig.enabled(template_root):
        logger.info(
            "Twig-Watch deaktiviert (Vorlagenverzeichnis fehlt)."
        )
        return
    watch_dir = twig.watch_dir(template_root)
    patterns = [
        os.path.join(watch_dir, "*.twig"),
        os.path.join(watch_dir, "**", "*.twig"),
    ]
    observer.schedule_watch(
        watch_dir,
        patterns,
        lambda: build_fn(root_path),
        recursive=True,
        key=(build_fn, root_path),
    )
    print("Twig-Watch aktiv", flush=True)


def schedule_watch_paths(observer, root_path, paths, build_fn):
    """watch-Pfade des Build-Plans (absolut, aus template watch).

    Ein Ordner wird rekursiv beobachtet, eine Datei über ihren Ordner
    mit genau diesem Dateinamen als Muster.
    """
    for path in paths:
        if os.path.isdir(path):
            observer.schedule_watch(
                path,
                None,
                lambda: build_fn(root_path),
                recursive=True,
                key=(build_fn, root_path),
            )
        else:
            observer.schedule_watch(
                os.path.dirname(path),
                [path],
                lambda: build_fn(root_path),
                key=(build_fn, root_path),
            )
        print(f"Vorlage-Watch aktiv: {path}", flush=True)
