#!/usr/bin/env python3
"""Génère une vraie page par rubrique (savoir-faire/index.html, etc.) à partir de index.html.

index.html est la seule source à modifier. Après chaque modification, lancer :
    python3 outils/pages.py
Chaque page reçoit son titre, sa description et son adresse propres (référencement).
"""
import re, pathlib, html

ROOT = pathlib.Path(__file__).resolve().parent.parent
SITE = 'https://grosoeuvreinter.com/'
PAGES = {
 'accueil': ('Entreprise de gros œuvre et BTP à Cotonou, Bénin · Gros Œuvre International',
   "Gros Œuvre International, entreprise de BTP à Cotonou depuis 2002 : génie civil, travaux publics, réseaux électriques HTA/BT et forages au Bénin, au Togo et en Côte d'Ivoire. Demandez votre devis."),
 'savoir-faire': ('Génie civil, routes, réseaux HTA/BT et forages au Bénin · Nos métiers · GOI',
   "Bâtiment et génie civil, routes et voirie, assainissement, réseaux électriques HTA/BT, forages solaires, étanchéité, conteneurs pliables, panneaux décoratifs et fourniture d'équipements : les métiers de Gros Œuvre International au Bénin."),
 'realisations': ('Réalisations BTP au Bénin et au Togo · Gros Œuvre International',
   "Chantiers réalisés par Gros Œuvre International : centre SBEE à Porto-Novo, réseaux HTA/BT pour VINCI Energies, routes nationales au Togo, forages WAPCO, étanchéité du Sofitel de Cotonou."),
 'entreprise': ("Entreprise BTP à Cotonou depuis 2002 · Gros Œuvre International",
   "Créée en 2002 à Cotonou, Gros Œuvre International réunit ingénieurs génie civil, génie électrique et techniciens pour vos travaux au Bénin et dans la sous-région."),
 'expertise': ('Conseils de chantier : béton, réseaux électriques, forages · GOI Bénin',
   "Articles techniques de Gros Œuvre International : contrôles avant coulage du béton, étapes d'un chantier HTA/BT, forage à pompe solaire."),
 'carrieres': ('Emplois BTP au Bénin : ingénieurs et techniciens · Gros Œuvre International',
   "Ingénieurs, techniciens réseaux, conducteurs de travaux : postulez chez Gros Œuvre International, entreprise de travaux publics à Cotonou."),
 'contact': ('Devis travaux de gros œuvre à Cotonou · Contact Gros Œuvre International',
   "Demandez votre devis de travaux de génie civil, routes, réseaux électriques ou forages au Bénin : formulaire, WhatsApp +229 97 82 77 47."),
}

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
    return s

src = (ROOT / 'index.html').read_text(encoding='utf-8')
(ROOT / 'index.html').write_text(page(src, 'accueil'), encoding='utf-8')
src = (ROOT / 'index.html').read_text(encoding='utf-8')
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
sm += [f'  <url><loc>{SITE}mentions-legales.html</loc><priority>0.2</priority></url>',
       f'  <url><loc>{SITE}confidentialite.html</loc><priority>0.2</priority></url>', '</urlset>', '']
(ROOT / 'sitemap.xml').write_text('\n'.join(sm), encoding='utf-8')
print('Pages générées :', ', '.join(PAGES))
