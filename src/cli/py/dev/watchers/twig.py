import os

TEMPLATES_DIR = "templates"


def watch_dir(template_root):
    return os.path.join(template_root, TEMPLATES_DIR)


def _list_twig_files(template_root):
    directory = watch_dir(template_root)
    if not os.path.isdir(directory):
        return []
    files = []
    for root, _dirs, names in os.walk(directory):
        for name in names:
            if name.endswith(".twig"):
                files.append(os.path.join(root, name))
    return files


def enabled(template_root):
    return os.path.isdir(watch_dir(template_root))


def files_fn(template_root):
    return lambda: _list_twig_files(template_root)
