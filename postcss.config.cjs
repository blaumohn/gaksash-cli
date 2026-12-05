const path = require("node:path");

// Gehört zum Paket: Module für @import (z. B. github-markdown-css)
// kommen zuletzt aus node_modules der Paketwurzel, damit ein Projekt
// ohne eigenes node_modules baut.
module.exports = {
  plugins: [
    require("postcss-import")({
      path: [path.join(__dirname, "node_modules")],
    }),
  ],
};
