import errno
import stat

STATE_DIR = "var/state"
SKIPPED_TOP_LEVEL = {"locks"}


class RuntimeTokenMigrator:
    """Übernimmt den Zustand eigener Module in den neuen App-Ordner.

    Der Name stammt aus der Zeit, als nur var/state/tokens übernommen
    wurde. Heute gehen alle Unterordner von var/state mit, außer locks;
    Dateien direkt unter var/state, symbolische Links und halbfertige
    Dateien (.tmp) bleiben zurück. Jeder Fehler außer ENOENT bricht ab.
    """

    def __init__(self, client, logger):
        self.client = client
        self.log = logger

    def migrate(self, active_dir: str, inactive_dir: str) -> None:
        src = f"{active_dir}/{STATE_DIR}"
        dst = f"{inactive_dir}/{STATE_DIR}"
        entries = self._list(src)
        for entry in entries or []:
            if self._is_state_folder(entry):
                self._migrate_folder(entry.filename, src, dst)

    def _is_state_folder(self, entry) -> bool:
        return (
            stat.S_ISDIR(entry.st_mode)
            and entry.filename not in SKIPPED_TOP_LEVEL
        )

    def _migrate_folder(self, name: str, src: str, dst: str) -> None:
        count = self._copy_tree(f"{src}/{name}", f"{dst}/{name}")
        self.log(f"Zustand migriert: {name}: {count} Dateien")

    def _copy_tree(self, src: str, dst: str) -> int:
        count = 0
        for entry in self._list(src) or []:
            if stat.S_ISDIR(entry.st_mode):
                count += self._copy_tree(
                    f"{src}/{entry.filename}",
                    f"{dst}/{entry.filename}",
                )
            elif self._is_copyable(entry):
                count += self._copy_file(entry.filename, src, dst)
        return count

    @staticmethod
    def _is_copyable(entry) -> bool:
        name = entry.filename
        if not stat.S_ISREG(entry.st_mode):
            return False
        return not (name.endswith(".tmp") or ".tmp." in name)

    def _copy_file(self, name: str, src: str, dst: str) -> int:
        data = self._read(f"{src}/{name}")
        if data is None:
            return 0
        self.client.ensure_dir(dst)
        self.client.put_bytes(f"{dst}/{name}", data)
        return 1

    def _list(self, path: str):
        try:
            return self.client.listdir_attr(path)
        except OSError as exc:
            if exc.errno == errno.ENOENT:
                return None
            raise

    def _read(self, path: str):
        try:
            with self.client.open(path, "rb") as file:
                return file.read()
        except OSError as exc:
            if exc.errno == errno.ENOENT:
                return None
            raise
