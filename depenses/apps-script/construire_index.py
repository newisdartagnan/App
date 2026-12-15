"""Construit Index.html (l'application servie par Apps Script) à partir de ../app.
Lancer : python3 construire_index.py   (après toute modification de ../app)."""
from pathlib import Path
ici = Path(__file__).resolve().parent
app = ici.parent / 'app'
css = (app / 'style.css').read_text(encoding='utf-8')
js = (app / 'demo.js').read_text(encoding='utf-8') + '\n' + (app / 'app.js').read_text(encoding='utf-8')
html = (app / 'index.html').read_text(encoding='utf-8')
for ligne in ['  <link rel="manifest" href="manifest.webmanifest">\n', '  <link rel="icon" href="icons/icon-192.png">\n',
              '  <link rel="apple-touch-icon" href="icons/icon-192.png">\n']:
    html = html.replace(ligne, '')
html = html.replace('  <link rel="stylesheet" href="style.css">', '  <style>\n' + css + '\n  </style>')
# Apps Script retire les commentaires JavaScript sans tenir compte des chaînes : « https:// » ou
# « image/* » dans un texte serait pris pour un début de commentaire et casserait le programme.
# On écrit donc la barre « \\u002F » (même valeur une fois interprétée par le navigateur).
js = js.replace('://', ':\\u002F\\u002F').replace('image/*', 'image\\u002F*')
html = html.replace('  <script src="demo.js"></script>\n  <script src="app.js"></script>', '  <script>\n' + js.replace('</script', '<\\/script') + '\n  </script>')
assert 'src="app.js"' not in html and 'href="style.css"' not in html
(ici / 'Index.html').write_text('<!-- Fichier construit par construire_index.py : modifier ../app puis relancer. -->\n' + html, encoding='utf-8')
print('Index.html :', len(html), 'caractères')
