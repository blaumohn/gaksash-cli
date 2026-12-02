/// <reference types="astro/client" />

declare namespace App {
  interface Locals {
    /** Sprache der Seite; gesetzt in `src/middleware.ts`. */
    lang: string;
    /** Beschriftungen für `lang`; gesetzt in `src/middleware.ts`. */
    copy: import('@/copy').Copy;
  }
}

/** Werte, die build.mjs aus BUILD_* und dem Inhalt an Astro übergibt. */
declare module 'virtual:handwerk/site' {
  type Texte = Record<string, string>;
  const site: {
    /** Anzeigename der Site (BUILD_SITE_NAME). */
    name: string;
    /** Sprachen aus BUILD_LANGS in ihrer Reihenfolge. */
    langs: string[];
    /** Inhalt von start.yaml unter BUILD_CONTENT_PATH. */
    start: { hero: { titel: Texte; text: Texte } };
  };
  export default site;
}
