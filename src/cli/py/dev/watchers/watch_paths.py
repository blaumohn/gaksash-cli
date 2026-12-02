"""watch-Pfade des Build-Plans der Vorlage für den Dev-Server.

Die Pfade wertet nur PHP aus (bin/cli template dev watch der
Paketwurzel); hier wird die Ausgabe nur gelesen, der Build-Plan nicht
ein zweites Mal.
"""

from .template_root import cli_command, command_error, run_cli


def overrides_args(overrides):
    """--overrides=<JSON> für bin/cli, ohne Wert keine Argumente."""
    return [] if overrides is None else [f"--overrides={overrides}"]


def watch_command(pipeline, overrides=None):
    return cli_command(
        ["template", pipeline, "watch", *overrides_args(overrides)]
    )


def resolve(root_path, pipeline, overrides=None):
    """Absolute watch-Pfade in erklärter Reihenfolge.

    Wirft RuntimeError mit der Meldung von template watch: stderr,
    bei leerem stderr stdout (Fehler der Konfiguration stehen dort),
    sind beide leer, Befehl und Exit-Code. Der Rückfall auf stdout
    gilt nur hier, nicht für template_root.
    """
    cmd = watch_command(pipeline, overrides)
    result = run_cli(root_path, cmd)
    if result.returncode != 0:
        if not result.stderr.strip() and result.stdout.strip():
            raise RuntimeError(result.stdout.strip())
        raise RuntimeError(command_error(cmd, result))
    return [line for line in result.stdout.splitlines() if line.strip()]
