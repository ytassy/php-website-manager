import { mkdir, copyFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import sharp from 'sharp';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const source = path.resolve(root, 'Docs/ressources');
const publicDir = path.resolve(root, 'public');
const brandDir = path.join(publicDir, 'brand');
const blue = { r: 0, g: 63, b: 165, alpha: 1 };

await mkdir(brandDir, { recursive: true });

const favicon = path.join(source, 'favicon.png');
const appIcon = path.join(source, 'fav_icon_hd.webp');
const logo = path.join(source, 'icon_fond_blanc.webp');

await copyFile(logo, path.join(brandDir, 'logo.webp'));

await sharp(favicon).resize(16, 16, { fit: 'contain', background: { ...blue, alpha: 0 } }).png().toFile(path.join(publicDir, 'favicon-16.png'));
await sharp(favicon).resize(32, 32, { fit: 'contain', background: { ...blue, alpha: 0 } }).png().toFile(path.join(publicDir, 'favicon-32.png'));

const iconBuffer = await sharp(appIcon).resize(512, 512, { fit: 'contain', background: { ...blue, alpha: 0 } }).png().toBuffer();
await sharp(iconBuffer).toFile(path.join(publicDir, 'icon-512.png'));
await sharp(iconBuffer).resize(192, 192).png().toFile(path.join(publicDir, 'icon-192.png'));
await sharp(iconBuffer).resize(180, 180).png().toFile(path.join(publicDir, 'apple-touch-icon.png'));

// Version maskable : fond plein, marge de sécurité de 20 %.
const safe = await sharp(appIcon).resize(410, 410, { fit: 'contain', background: blue }).png().toBuffer();
await sharp({ create: { width: 512, height: 512, channels: 4, background: blue } })
  .composite([{ input: safe, gravity: 'center' }])
  .png()
  .toFile(path.join(publicDir, 'icon-maskable-512.png'));

await writeFile(path.join(publicDir, 'site.webmanifest'), JSON.stringify({
  name: 'PHP Website Manager',
  short_name: 'Website Manager',
  description: 'Gestionnaire de fichiers et de sauvegardes pour sites web',
  start_url: './',
  scope: './',
  display: 'standalone',
  background_color: '#F7F8FC',
  theme_color: '#252D78',
  icons: [
    { src: 'icon-192.png', sizes: '192x192', type: 'image/png' },
    { src: 'icon-512.png', sizes: '512x512', type: 'image/png' },
    { src: 'icon-maskable-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
  ],
}, null, 2) + '\n');

console.log('Icônes et manifeste générés dans public/.');
