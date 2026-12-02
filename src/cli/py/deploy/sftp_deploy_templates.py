from cli.py.util.roots import package_root

RESOURCE_DIR = package_root() / "src/resources/deploy-root"


def resource_path(name):
    return RESOURCE_DIR / name
