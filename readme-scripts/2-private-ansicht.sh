# ## Private Ansicht einrichten
#
# Die private Seite `privat-demo` der Testvorlage öffnet sich per
# URL-Token, ohne Login; die Kontaktseite ist öffentlich.
#
# ```bash
token="$(cli token dev add demo)"
curl --fail --silent --show-error "http://127.0.0.1:8080/privat?token=${token}" \
  | grep -q '</html>'
curl --fail --silent --show-error "http://127.0.0.1:8080/kontakt" \
  | grep -q '</html>'
# ```
