"""Helfer für Node-Abhängigkeiten der Vorlage: Skip oder Fehlschlag."""

import os
import unittest
from pathlib import Path
from unittest.mock import patch

from tests.py.template_deps import (
    ENV,
    TemplateDepsMissing,
    require_template_deps,
)

MISSING = Path("/gibt-es-nicht/vorlage/node_modules")


class TemplateDepsTest(unittest.TestCase):
    def test_fehlt_ordner_mit_pflicht_schlaegt_fehl(self):
        with (
            patch.dict(os.environ, {ENV: "1"}),
            self.assertRaises(TemplateDepsMissing) as ctx,
        ):
            require_template_deps(
                MISSING, "vorlage/node_modules", "Hinweis"
            )

        self.assertIsInstance(ctx.exception, AssertionError)
        self.assertIn("vorlage/node_modules", str(ctx.exception))

    def test_fehlt_ordner_ohne_pflicht_ueberspringt_mit_grund(self):
        with patch.dict(os.environ, {}, clear=False):
            os.environ.pop(ENV, None)
            with self.assertRaises(unittest.SkipTest) as ctx:
                require_template_deps(
                    MISSING, "vorlage/node_modules", "Hinweis"
                )

        self.assertIn(
            "vorlage/node_modules fehlt; Hinweis", str(ctx.exception)
        )

    def test_vorhandener_ordner_laesst_test_laufen(self):
        with patch.dict(os.environ, {ENV: "1"}):
            require_template_deps(
                Path(__file__).parent, "tests/py", "Hinweis"
            )


if __name__ == "__main__":
    unittest.main()
