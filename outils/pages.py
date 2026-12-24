#!/usr/bin/env python3
"""Génère les 7 pages (index.html, savoir-faire/index.html, etc.) à partir de outils/source.html.

outils/source.html est la seule source à modifier : index.html est généré, comme les autres pages.
Après chaque modification, lancer :
    python3 outils/pages.py
Chaque page reçoit son titre, sa description, son adresse et seulement sa propre rubrique :
des pages au contenu identique sont vues comme des doublons par Google.
"""
import re, pathlib, html

ROOT = pathlib.Path(__file__).resolve().parent.parent
SITE = 'https://grosoeuvreinter.com/'
PAGES = {
 'accueil': ("Gros Œuvre International · BTP au Bénin",
   "Gros Œuvre International, entreprise de BTP à Cotonou depuis 2002 : génie civil, travaux publics, réseaux électriques HTA/BT et forages au Bénin, au Togo et en Côte d'Ivoire. Demandez votre devis."),
 'savoir-faire': ("Nos métiers · Gros Œuvre International",
   "Bâtiment et génie civil, routes et voirie, assainissement, réseaux électriques HTA/BT, forages solaires, étanchéité, conteneurs pliables et panneaux décoratifs : les métiers de Gros Œuvre International au Bénin."),
 'realisations': ("Réalisations · Gros Œuvre International",
   "Chantiers réalisés par Gros Œuvre International : centre SBEE à Porto-Novo, réseaux HTA/BT pour VINCI Energies, routes nationales au Togo, forages WAPCO, étanchéité du Sofitel de Cotonou."),
 'entreprise': ("L'entreprise · Gros Œuvre International",
   "Créée en 2002 à Cotonou, Gros Œuvre International réunit ingénieurs génie civil, génie électrique et techniciens pour vos travaux au Bénin et dans la sous-région."),
 'expertise': ("Expertise · Gros Œuvre International",
   "Articles techniques de Gros Œuvre International : contrôles avant coulage du béton, étapes d'un chantier HTA/BT, forage à pompe solaire."),
 'carrieres': ("Carrières · Gros Œuvre International",
   "Ingénieurs, techniciens réseaux, conducteurs de travaux : postulez chez Gros Œuvre International, entreprise de travaux publics à Cotonou."),
 'contact': ("Devis et contact · Gros Œuvre International",
   "Demandez votre devis de travaux de génie civil, routes, réseaux électriques ou forages au Bénin : formulaire, WhatsApp +229 97 82 77 47."),
}

VUE = re.compile(r'^<section class="view" id="view-([a-z-]+)".*?^</section>\n', re.S | re.M)

def page(src, key):
    title, desc = PAGES[key]
    url = SITE if key == 'accueil' else f'{SITE}{key}/'
    t, d = html.escape(title, quote=True), html.escape(desc, quote=True)
    s = re.sub(r'<html lang="fr"[^>]*>', f'<html lang="fr" data-page="{key}">', src, count=1)
    s = re.sub(r'<base href="[^"]*">\n?', '', s)
    if key != 'accueil':
        s = s.replace('<meta charset="utf-8">', '<meta charset="utf-8">\n<base href="../">', 1)
    s = re.sub(r'<title>.*?</title>', f'<title>{t}</title>', s, count=1)
    s = re.sub(r'<meta name="description" content="[^"]*">', f'<meta name="description" content="{d}">', s, count=1)
    s = re.sub(r'<link rel="canonical" href="[^"]*">', f'<link rel="canonical" href="{url}">', s, count=1)
    s = re.sub(r'<meta property="og:url" content="[^"]*">', f'<meta property="og:url" content="{url}">', s, count=1)
    s = re.sub(r'<meta property="og:title" content="[^"]*">', f'<meta property="og:title" content="{t}">', s, count=1)
    s = re.sub(r'<meta property="og:description" content="[^"]*">', f'<meta property="og:description" content="{d}">', s, count=1)
    s = VUE.sub(lambda m: m.group(0) if m.group(1) == key else '', s)
    s = s.replace('<!DOCTYPE html>', '<!DOCTYPE html>\n<!-- Page générée : modifier outils/source.html puis lancer python3 outils/pages.py -->', 1)
    return s

src = (ROOT / 'outils' / 'source.html').read_text(encoding='utf-8')
vues = VUE.findall(src)
if sorted(vues) != sorted(PAGES):
    raise SystemExit(f'Rubriques trouvées dans source.html : {vues}, attendues : {list(PAGES)}')
(ROOT / 'index.html').write_text(page(src, 'accueil'), encoding='utf-8')
for key in PAGES:
    if key == 'accueil':
        continue
    d = ROOT / key
    d.mkdir(exist_ok=True)
    (d / 'index.html').write_text(page(src, key), encoding='utf-8')

urls = [SITE] + [f'{SITE}{k}/' for k in PAGES if k != 'accueil']
sm = ['<?xml version="1.0" encoding="UTF-8"?>', '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">']
for u in urls:
    sm.append(f'  <url><loc>{u}</loc><changefreq>monthly</changefreq><priority>{"1.0" if u == SITE else "0.8"}</priority></url>')
# Mentions légales et confidentialité sont en noindex : elles ne vont pas dans le sitemap.
sm += ['</urlset>', '']
(ROOT / 'sitemap.xml').write_text('\n'.join(sm), encoding='utf-8')
print('Pages générées :', ', '.join(PAGES))
