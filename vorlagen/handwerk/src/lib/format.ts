/**
 * Preise sind Inhalt (Betrag in Cent, Währung EUR); die Seite formatiert
 * sie je Sprache, z. B. de „25,00 €“, en „€25.00“.
 */
export function formatPrice(cents: number, lang: string): string {
  return new Intl.NumberFormat(lang, {
    style: 'currency',
    currency: 'EUR',
  }).format(cents / 100);
}

/**
 * Weg einer Seite der Site-Definition (z. B. `/leistungen`) mit
 * BUILD_BASE_PATH als Präfix, ohne Schrägstrich am Ende.
 */
export function pageUrl(path: string): string {
  return `${import.meta.env.BASE_URL.replace(/\/$/, '')}${path}`;
}

/**
 * URL eines Bilds aus der public-Ausgabe media/ (z. B.
 * `werkstuecke/schuh.svg`) mit BUILD_BASE_PATH als Präfix.
 */
export function mediaUrl(file: string): string {
  return pageUrl(`/media/${file}`);
}
