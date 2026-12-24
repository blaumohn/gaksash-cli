# ## CI ausführen
#
# `cli ci <pipeline>` führt die CI-Pipeline des Projekts aus: Es klont
# das Projekt in einen Arbeitsordner, installiert, baut und prüft dort.
# Das Gerüst deployt nichts selbst; Preview- und Prod-Deploy gehören den
# Vorlage-Repos (siehe oben) und den Instanzen, die auf ihnen aufbauen.
#
# ```bash
cli ci dev
# ```
