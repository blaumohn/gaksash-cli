# ## Set up private view
#
# The test template's private page `privat-demo` opens via a URL
# token, without login; the contact page is public.
#
# ```bash
token="$(cli token dev add demo)"
curl --fail --silent --show-error "http://127.0.0.1:8080/privat?token=${token}" \
  | grep -q '</html>'
curl --fail --silent --show-error "http://127.0.0.1:8080/kontakt" \
  | grep -q '</html>'
# ```
