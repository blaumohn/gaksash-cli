/**
 * Icon geometry. Entries hold only what an SVG needs to draw itself
 * (paths, viewBox, stroke/fill defaults). Sizing, colour and state classes are
 * decided at the call site via `<Icon name="…" class="…" />`.
 */
export interface IconDefinition {
  paths: { d: string; class?: string }[];
  viewBox: string;
  width?: number;
  height?: number;
  fill?: string;
  fillRule?: 'evenodd' | 'nonzero' | 'inherit';
  clipRule?: 'evenodd' | 'nonzero' | 'inherit';
  stroke?: string;
  strokeWidth?: string;
  strokeLinecap?: 'butt' | 'round' | 'square' | 'inherit';
  strokeLinejoin?: 'round' | 'inherit' | 'miter' | 'bevel';
}

export const Icons = {
  menu: {
    paths: [
      {
        d: 'M3 6h18',
      },
      {
        d: 'M3 12h18',
      },
      {
        d: 'M3 18h18',
      },
    ],
    width: 24,
    height: 24,
    viewBox: '0 0 24 24',
    fill: 'none',
    strokeWidth: '2',
    strokeLinecap: 'round',
    strokeLinejoin: 'round',
    stroke: 'currentColor',
  },
  close: {
    paths: [
      {
        d: 'M18 6 6 18',
      },
      {
        d: 'm6 6 12 12',
      },
    ],
    width: 24,
    height: 24,
    viewBox: '0 0 24 24',
    fill: 'none',
    strokeWidth: '2',
    strokeLinecap: 'round',
    strokeLinejoin: 'round',
    stroke: 'currentColor',
  },
  moon: {
    paths: [
      {
        d: 'M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z',
      },
    ],
    width: 24,
    height: 24,
    viewBox: '0 0 24 24',
    fill: 'none',
    strokeWidth: '2',
    strokeLinecap: 'round',
    strokeLinejoin: 'round',
    stroke: 'currentColor',
  },
  sun: {
    paths: [
      {
        d: 'M12 8a4 4 0 1 0 0 8 4 4 0 1 0 0-8Z',
      },
      {
        d: 'M12 8a2 2 0 1 0 4 4',
      },
      {
        d: 'M12 2v2',
      },
      {
        d: 'M12 20v2',
      },
      {
        d: 'm4.93 4.93 1.41 1.41',
      },
      {
        d: 'm17.66 17.66 1.41 1.41',
      },
      {
        d: 'M2 12h2',
      },
      {
        d: 'M20 12h2',
      },
      {
        d: 'm6.34 17.66-1.41 1.41',
      },
      {
        d: 'm19.07 4.93-1.41 1.41',
      },
    ],
    width: 24,
    height: 24,
    viewBox: '0 0 24 24',
    fill: 'none',
    strokeWidth: '2',
    strokeLinecap: 'round',
    strokeLinejoin: 'round',
    stroke: 'currentColor',
  },
} satisfies Record<string, IconDefinition>;

export type IconName = keyof typeof Icons;
