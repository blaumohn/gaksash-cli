import { de } from './de';
import { en } from './en';

/**
 * Eine Tabelle mit Oberflächen-Beschriftungen je Sprache. `Copy` ist die
 * Form der englischen Tabelle; jede andere Sprache liefert jeden Schlüssel.
 * build.mjs bricht vor Astro ab, wenn für eine Sprache aus BUILD_LANGS
 * keine Datei src/copy/<lang>.ts vorliegt.
 */
export type Copy = typeof en;

const tables: Record<string, Copy> = { de, en };

export function getCopy(lang: string): Copy {
  const table = tables[lang];
  if (!table) {
    throw new Error(`src/copy: keine Beschriftungen für Sprache ${lang}`);
  }
  return table;
}
