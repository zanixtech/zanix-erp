ZANIX TECHNOLOGIES · BRAND ASSETS
=================================

mark/
  svg/  Vector masters of the mark (the orbit x). Use these wherever possible.
        zanix-mark-full-color   on white or light backgrounds
        zanix-mark-on-dark      on Ink / dark backgrounds
        zanix-mark-on-red       on Zanix Red backgrounds
        zanix-mark-mono-black   one-colour (stamps, engraving, fax, embossing)
        zanix-mark-mono-white   one-colour reversed
        zanix-mark-small-*      simplified mark for sizes under 64 px (no orbits)
  png/  Transparent PNG renders at 256 / 512 / 1024 px (small mark at 64 / 128 px).

app-icon/
  zanix-app-icon.svg        1024 x 1024 master (square: iOS and Android round the corners themselves)
  zanix-app-icon-1024.png   App Store / Play Store listing
  zanix-app-icon-512.png    Play Store, PWA
  zanix-app-icon-192.png    Android / PWA
  zanix-app-icon-180.png    iPhone
  zanix-app-icon-167.png    iPad Pro
  zanix-app-icon-152.png    iPad
  zanix-app-icon-120.png    iPhone (older)

favicon/   Copy these files to the root of the website.
  favicon.ico (16/32/48), favicon.svg, favicon-16/32/48/96.png,
  apple-touch-icon.png (180), icon-192.png, icon-512.png, site.webmanifest

  Paste into <head>:
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <link rel="manifest" href="/site.webmanifest">
    <meta name="theme-color" content="#C8102E">

social/
  zanix-profile-picture  400 and 800 px (platforms crop it to a circle; the mark stays inside)

loader/
  zanix-loader.html   Working demo. It contains three marked blocks to copy into your site:
                      CSS (into your stylesheet), MARKUP (right after <body>), SCRIPT (before </body>).
                      It hides itself after the page loads. For single-page apps call
                      ZanixLoader.show() and ZanixLoader.hide() yourself.
                      Add class "zx-dark" to the loader element for the dark version.
                      Change size with the --zx-size CSS variable (default 140px).
                      Respects the visitor's "reduce motion" setting.

brand-colors.css   Brand colours as CSS variables (with RGB and CMYK in comments).

WORDMARK ("zani" + orbit x + TECHNOLOGIES)
  Not included as files yet. The wordmark is set in Space Grotesk, and the font
  could not be downloaded in the workspace these files were made in, so exact
  outlined vector files could not be produced.
  For now: open the "Zanix logo" board on the design canvas and use
  Share > Export to download it as an image or PDF.
  For final vector files: send the Space Grotesk font file (free from Google Fonts),
  and outlined SVG / PDF / PNG versions in every colourway can be generated.

Colours: Zanix Red #C8102E · Deep Red #7A0E1E · Ink #1C1517 · Graphite #5E5457
         Orbit Grey #CDBFC2 · Blush #F6C9CF · Paper #FAF8F7
