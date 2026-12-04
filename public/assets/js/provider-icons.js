// The sign-in providers' logos on their buttons, drawn inline so nothing is
// fetched from any of them. Decorative: the button text names the provider.
// Each keeps its own brand colour, never currentColor.
const SVG = 'http://www.w3.org/2000/svg';

const LOGOS = {
  google: {
    viewBox: '0 0 48 48',
    paths: [
      ['#EA4335', 'M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z'],
      ['#4285F4', 'M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z'],
      ['#FBBC05', 'M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z'],
      ['#34A853', 'M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z'],
    ],
  },
  twitch: {
    viewBox: '0 0 24 24',
    paths: [
      ['#9146FF', 'M11.571 4.714h1.715v5.143H11.57zm4.715 0H18v5.143h-1.714zM6 0L1.714 4.286v15.428h5.143V24l4.286-4.286h3.428L22.286 12V0zm14.571 11.143l-3.428 3.428h-3.429l-3 3v-3H6.857V1.714h13.714z'],
    ],
  },
  // The NETWORK XXIII mark, the red "23" (#441): the central site's own favicon
  // shape, from branding/networkxxiii-23.svg in the NetWorkXXIII repository.
  networkxxiii: {
    viewBox: '6.05 117.72 258 218',
    paths: [
      ['#cd2127', 'M6.05 314.7 73.83 231.6Q83.09 220.26 88.66 211.63Q94.23 203 96.64 195.47Q99.04 187.95 99.04 180.01Q99.04 164.73 90.57 156.1Q82.1 147.47 68.79 147.47Q55.22 147.47 44.93 155.2Q34.65 162.94 26.55 179.13L7.34 160.61Q18.11 139.49 33.66 128.6Q49.22 117.72 69.71 117.72Q86.65 117.72 99.39 125.53Q112.12 133.34 119.14 147.34Q126.16 161.33 126.16 179.82Q126.16 193.03 123.36 203.51Q120.56 214 113.8 224.69Q107.05 235.38 95.05 249.86L41.67 313.79ZM6.05 333.72V314.7L29.58 305.12H130.05V333.72ZM195.94 335.72Q177.09 335.72 161.82 327.84Q146.55 319.96 136.05 304.85L155.38 282.99Q161.38 293.32 172.06 299.39Q182.75 305.46 195.47 305.46Q207.63 305.46 216.46 300.3Q225.29 295.13 230.29 285.75Q235.28 276.36 235.28 264.07Q235.28 251.19 230.29 242.08Q225.29 232.96 216.09 227.91Q206.88 222.87 193.97 222.87Q189.12 222.87 184.05 223.62Q178.97 224.37 174.71 225.91L187.08 207.49Q192.5 204.9 198.69 203.25Q204.87 201.59 210.98 201.59Q225.94 201.59 237.96 209.65Q249.97 217.7 257.01 232.06Q264.05 246.42 264.05 265.69Q264.05 286.38 255.44 302.21Q246.84 318.03 231.55 326.87Q216.26 335.72 195.94 335.72ZM174.71 225.91V206.72L227.81 137.42L261.87 136.91L206.82 207.87ZM145.29 146.59V117.72H261.87V136.91L237.29 146.59Z'],
    ],
  },
};

/** The provider's logo as an inline SVG element, or null for an unknown provider. */
export function providerIcon(providerId) {
  const logo = LOGOS[providerId];
  if (!logo) return null;
  const svg = document.createElementNS(SVG, 'svg');
  svg.setAttribute('viewBox', logo.viewBox);
  svg.setAttribute('class', 'provider-icon');
  svg.setAttribute('aria-hidden', 'true');
  svg.setAttribute('focusable', 'false');
  for (const [fill, d] of logo.paths) {
    const path = document.createElementNS(SVG, 'path');
    path.setAttribute('fill', fill);
    path.setAttribute('d', d);
    svg.append(path);
  }
  return svg;
}

/** Fills `element` with the provider's logo followed by `text`. */
export function withProviderIcon(element, providerId, text) {
  const icon = providerIcon(providerId);
  const label = document.createElement('span');
  label.textContent = text;
  element.replaceChildren(...(icon ? [icon] : []), label);
  element.classList.add('has-provider-icon');
}
