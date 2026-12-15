# Application Android

L'application est une PWA (application web installable). Il y a deux façons de
l'avoir sur le téléphone du directeur financier. La première suffit dans la
plupart des cas.

## 1. Installation directe depuis Chrome (recommandé, 1 minute)

1. Sur le téléphone Android, ouvrir **Chrome** à l'adresse
   `https://newisdartagnan.github.io/app/`.
2. Menu **⋮** > **Installer l'application** (ou « Ajouter à l'écran d'accueil »).
3. L'icône « Dépenses » apparaît parmi les applications. Chrome crée un vrai
   paquet Android (WebAPK) : l'application s'ouvre en plein écran, sans barre
   d'adresse, et fonctionne hors connexion pour la consultation.

Les mises à jour sont automatiques : à chaque modification publiée sur GitHub,
l'application se met à jour à l'ouverture suivante.

## 2. Fichier APK (pour la distribuer ou la mettre sur le Play Store)

1. Aller sur **https://www.pwabuilder.com**, coller
   `https://newisdartagnan.github.io/app/` et lancer l'analyse.
2. **Package for stores** > **Android** > **Generate package**.
   Identifiant du paquet proposé : `io.github.newisdartagnan.depenses`.
3. Télécharger le .zip : il contient l'APK (installation directe), l'AAB (Play
   Store), la **clé de signature** et `assetlinks.json`.
4. **Gardez la clé de signature et son mot de passe en lieu sûr** : sans elle,
   impossible de publier une mise à jour de l'APK.
5. Pour que l'APK s'affiche sans barre d'adresse, le fichier `assetlinks.json`
   doit être publié à `https://newisdartagnan.github.io/.well-known/assetlinks.json`.
   Cela demande un dépôt nommé `newisdartagnan.github.io`. Envoyez-moi le
   fichier et je m'en occupe.

L'APK n'est qu'une enveloppe : il affiche l'application web. Les mises à jour
du code se font toujours en publiant sur GitHub, sans regénérer l'APK.
