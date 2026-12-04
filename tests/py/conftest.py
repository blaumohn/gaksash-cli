"""Gemeinsame pytest-Konfiguration der Python-Tests."""


def pytest_configure(config):
    config.addinivalue_line(
        "markers",
        "apache: braucht echten Apache mit mod_php 8.2; "
        "läuft in der CI im Dienst apache-test",
    )
