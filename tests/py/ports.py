"""Freie lokale Ports für Tests, die Server starten."""

import socket


def free_port():
    """Freien TCP-Port auf 127.0.0.1 ermitteln und wieder freigeben."""
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]
