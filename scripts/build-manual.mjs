import { cp, mkdir, readdir, rm, readFile, writeFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { marked } from 'marked';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const sourceDirectory = join(root, 'docs', 'bedienungsanleitung');
const outputDirectory = join(root, 'www', 'anleitung');
const imageSource = join(sourceDirectory, 'bilder');
const manuals = [
  {
    route: 'registrierung',
    file: 'registrierung.md',
    title: 'Registrierungsprozess',
    description: 'Registrierung beantragen, Freigabe abwarten und Benutzerkonto aktivieren.',
  },
  {
    route: 'trainer',
    file: 'trainer.md',
    title: 'Anleitung für Trainer',
    description: 'Kalender, Platz- und Fahrzeuganfragen sowie eigene Buchungen verwalten.',
  },
  {
    route: 'verwalter-admin',
    file: 'verwalter-admin.md',
    title: 'Anleitung für Verwalter und Admins',
    description: 'Anfragen und Buchungen verwalten sowie Ressourcen und Benutzer administrieren.',
  },
];

const slugify = heading => heading
  .toLocaleLowerCase('de')
  .normalize('NFC')
  .replace(/[^\p{L}\p{N}\s-]/gu, '')
  .trim()
  .replace(/\s+/g, '-');

const renderer = new marked.Renderer();
renderer.heading = function ({ depth, text, tokens }) {
  const chapter = text.match(/^Kapitel (\d+):/);
  const id = chapter ? `kapitel-${chapter[1]}` : slugify(text);
  return `<h${depth} id="${id}">${this.parser.parseInline(tokens)}</h${depth}>\n`;
};

const navigation = `<nav class="manual-navigation" aria-label="Anleitungen">
  <a href="/anleitung/registrierung/">Registrierung</a>
  <a href="/anleitung/trainer/">Trainer</a>
  <a href="/anleitung/verwalter-admin/">Verwalter / Admin</a>
</nav>`;

const renderPage = async (title, description, source) => {
  const content = (await marked.parse(source, { gfm: true, renderer }))
    .replaceAll('src="bilder/', 'src="/anleitung/bilder/');
  return `<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="description" content="${description}">
  <title>${title} · Platz- und Busbelegung</title>
  <link rel="stylesheet" href="/assets/build/app.css">
  <link rel="stylesheet" href="/assets/css/manual.css">
</head>
<body>
  <nav class="navbar navbar-expand navbar-club" aria-label="Hauptnavigation">
    <div class="container-fluid">
      <a class="navbar-brand fw-semibold" href="/?calendar=pitch">
        <img class="navbar-brand-logo" src="/assets/images/vfl-kaufering-wappen.png" alt="Wappen des VfL Kaufering">
        <span class="navbar-brand-title">Platz- und Busbelegung</span>
      </a>
      <div class="navbar-nav ms-auto flex-row align-items-center gap-3">
        <a class="nav-link" href="/?calendar=pitch">Kalender</a>
        <a class="nav-link" href="/?page=login">Anmelden</a>
      </div>
    </div>
  </nav>
  <main class="page-shell manual-page">
    <article class="panel-card p-4 p-md-5 manual-content">
${navigation}
${content}
    </article>
  </main>
</body>
</html>
`;
};

await mkdir(outputDirectory, { recursive: true });
await rm(join(outputDirectory, 'bilder'), { recursive: true, force: true });
await mkdir(join(outputDirectory, 'bilder'), { recursive: true });
for (const image of await readdir(imageSource)) {
  if (image.endsWith('.png')) {
    await cp(join(imageSource, image), join(outputDirectory, 'bilder', image));
  }
}

for (const manual of manuals) {
  const source = await readFile(join(sourceDirectory, manual.file), 'utf8');
  const destination = join(outputDirectory, manual.route);
  await mkdir(destination, { recursive: true });
  await writeFile(
    join(destination, 'index.html'),
    await renderPage(manual.title, manual.description, source),
  );
}

const overview = `# Online-Anleitungen

Wähle die Anleitung passend zu deiner Aufgabe:

1. [Registrierungsprozess](/anleitung/registrierung/) – Konto beantragen, Freigabe abwarten und aktivieren.
2. [Anleitung für Trainer](/anleitung/trainer/) – Platz- und Fahrzeuganfragen stellen und eigene Buchungen verwalten.
3. [Anleitung für Verwalter und Admins](/anleitung/verwalter-admin/) – Anfragen bearbeiten, Buchungen verwalten sowie Ressourcen und Benutzer administrieren.
`;
await writeFile(
  join(outputDirectory, 'index.html'),
  await renderPage(
    'Online-Anleitungen',
    'Anleitungen für Registrierung, Trainer, Verwalter und Admins.',
    overview,
  ),
);
