import { defineMiddleware } from 'astro:middleware';
import { getCopy } from '@/copy';

/**
 * Legt die Sprache der Seite (Parameter `lang`) und ihre Beschriftungen
 * einmal je Seite auf `Astro.locals`, damit keine Komponente sie neu
 * bestimmen muss. Läuft beim Build für jede vorgerenderte Seite.
 */
export const onRequest = defineMiddleware((context, next) => {
  const lang = String(context.params.lang ?? '');
  context.locals.lang = lang;
  context.locals.copy = getCopy(lang);
  return next();
});
