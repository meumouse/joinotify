# WordPress.org page artwork

This folder is **not shipped inside the plugin**. `scripts/deploy-svn.mjs` mirrors its contents to
the SVN `assets/` directory — which sits **next to** `trunk/`, outside the package users install.
It is where WordPress.org takes the banner, the icon and the screenshots of the public page from.

> Mind the shared name: the `assets/` folder **inside** the plugin (`assets/brand/`) holds runtime
> files (the brand SVGs) and still goes into the ZIP as usual. They are different things with the
> same name.

## Expected files

All of them are optional — the page works without them, it just looks bare.

| File | Size | Notes |
| --- | --- | --- |
| `banner-772x250.png` | 772 × 250 | Standard banner, at the top of the page. |
| `banner-1544x500.png` | 1544 × 500 | Retina banner. |
| `icon.svg` | vector | Icon in the search results and on the admin's plugin screens. |
| `icon-128x128.png` | 128 × 128 | PNG icon, for where the SVG is not used. |
| `icon-256x256.png` | 256 × 256 | Retina PNG icon. |
| `screenshot-1.png` | any | Matches item 1 of `== Screenshots ==` in `readme.txt`. |
| `screenshot-2.png` | any | Item 2, and so on. |

`.jpg` and `.gif` are accepted too (the banners here are `.jpg`).

## Icon

The icon is the Joinotify mark in white on the green rounded square (`#22c55e`). Its source is
`Branding/plugin-cover.svg` (and the `.ai` next to it) in the Joinotify design files. `icon.svg` is
that drawing without the editor's markup, and the two PNGs are rendered from it at their exact
sizes, so all three match. When the artwork changes, replace the three together.

The mark alone, without the square, is what the plugin itself shows: `assets/brand/` inside the
plugin and the white admin menu icon in `Admin\Menu`.

## Screenshots

Numbering is positional: `screenshot-N.png` is described by the N-th line of the
`== Screenshots ==` section of `readme.txt`. Today `readme.txt` declares four:

1. The visual workflow builder.
2. The workflow actions library.
3. Message history with delivery status.
4. Settings, with integrations and senders.

If you add, remove or reorder images here, update the `readme.txt` list with them — wrong captions
show on the public page.

Use a width of 1280 px or more; the directory scales images down, so small ones look blurry.

## Publishing

```bash
npm run deploy:assets
```

That is a dry run (nothing is published). Check the diff and publish with:

```bash
node scripts/deploy-svn.mjs --assets-only --commit
```

The public page takes about 15 minutes to reflect the change.
