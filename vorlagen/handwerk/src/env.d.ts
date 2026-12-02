/// <reference types="astro/client" />

declare namespace App {
  interface Locals {
    /** Sprache der Seite; gesetzt in `src/middleware.ts` (nur unter [lang]). */
    lang: string;
    /** Beschriftungen für `lang`; gesetzt in `src/middleware.ts` (nur unter [lang]). */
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
    /** Liste leistungen aus leistungen.yaml (Preis in Cent, EUR). */
    leistungen: {
      id: string;
      titel: Texte;
      text: Texte;
      preis_cent: number;
      hervorgehoben?: boolean;
    }[];
    /** Inhalt von oeffnungszeiten.yaml; jeder tag höchstens einmal. */
    oeffnungszeiten: {
      tage: {
        tag: 'mo' | 'di' | 'mi' | 'do' | 'fr' | 'sa' | 'so';
        von?: string;
        bis?: string;
        geschlossen?: true;
      }[];
      hinweis?: Texte;
    };
    /**
     * Werkstücke aus werkstuecke/*.yaml, sortiert nach Dateiname; id ist
     * der Dateiname ohne .yaml, bild liegt unter media/werkstuecke/.
     */
    werkstuecke: {
      id: string;
      titel: Texte;
      beschreibung: Texte;
      bild: string;
      bild_alt: Texte;
      leistung?: string;
    }[];
  };
  export default site;
}
