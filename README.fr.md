# emAPI Extended (emapiext)

[![License: GPL v3](https://img.shields.io/badge/license-GPL%20v3-blue.svg)](LICENSE)
[![Dolibarr](https://img.shields.io/badge/Dolibarr-18%20to%2025-263c5c.svg)](https://www.dolibarr.org)
[![PHP](https://img.shields.io/badge/PHP-%E2%89%A5%207.4-777bb4.svg)](https://www.php.net)
[![Latest release](https://img.shields.io/github/v/release/momodemo333/emapiext)](https://github.com/momodemo333/emapiext/releases/latest)

Des routes REST supplémentaires pour Dolibarr 18 à 25 : celles qui manquent à l'API du cœur, et des correctifs temporaires pour des routes du cœur cassées sur certaines versions.

*English version: [README.md](README.md).*

- **Temps passés** : lister, lire, créer, modifier sans perdre de champ, et lier des lignes à une facture (une par une ou par lots).
- **Documents** : générer le PDF d'un objet et joindre un fichier à un objet, par nom d'élément et identifiant, avec les contrôles de droits de l'objet.
- **Congés** : types de congés et soldes.
- **Correctifs** : signature HTML d'un utilisateur (Dolibarr 20 et suivantes), suppression d'un ticket (Dolibarr 20 à 24).

Aucune table SQL, aucun menu, aucune permission propre : le module ajoute seulement des routes sous `/emapiext/` et réutilise les permissions des modules du cœur.

## Prérequis

- Dolibarr 18.0 à 25.0, PHP 7.4 ou plus récent.
- Le module **API REST** du cœur activé (emapiext en dépend), et une clé API pour l'utilisateur appelant.

## Installation

1. Télécharger `module_emapiext-x.y.z.zip` depuis la [dernière release](https://github.com/momodemo333/emapiext/releases/latest) et le décompresser dans le répertoire `custom/` de Dolibarr (ou le déployer depuis *Accueil > Configuration > Modules > Déployer un module externe*).
2. Activer **emAPI Extended** dans *Accueil > Configuration > Modules*.
3. Les routes apparaissent dans l'explorateur d'API (`/api/index.php/explorer`), sous `emapiext`.

## Routes

Toutes les routes sont sous `/api/index.php/emapiext/` et s'authentifient comme l'API du cœur (en-tête `DOLAPIKEY`).

| Clé | Route | Nature | Permission |
|---|---|---|---|
| `status` | `GET /status` | ajout | tout utilisateur authentifié |
| `timespent.list` | `GET /timespent` | ajout | `projet/lire` |
| `timespent.get` | `GET /timespent/{id}` | ajout | `projet/lire` |
| `timespent.create` | `POST /timespent` | ajout | `projet/creer` |
| `timespent.update` | `PUT /timespent/{id}` | ajout | `projet/creer` |
| `timespent.setinvoiced` | `POST /timespent/{id}/setinvoiced` | ajout | `projet/creer` + `facture/lire` + `facture/creer` |
| `timespent.setnotinvoiced` | `POST /timespent/{id}/setnotinvoiced` | ajout | `projet/creer`, et `facture/creer` si la ligne est liée |
| `timespent.setinvoiced.batch` | `POST /timespent/setinvoiced` | ajout | `projet/creer` + `facture/lire` + `facture/creer` |
| `timespent.setnotinvoiced.batch` | `POST /timespent/setnotinvoiced` | ajout | `projet/creer`, et `facture/creer` si une ligne est liée |
| `documents.build` | `POST /documents/build` | ajout | permission d'écriture de l'élément (tableau plus bas) |
| `documents.attach` | `POST /documents/attach` | ajout | permission d'écriture de l'élément (tableau plus bas) |
| `holidays.types` | `GET /holidays/types` | ajout | `holiday/read` |
| `holidays.balances` | `GET /holidays/balances` | ajout | `holiday/read` (`holiday/readall` pour tout le monde) |
| `users.signature` | `PUT /users/{id}/signature` | correctif | administrateur, ou `user/user/creer`, ou soi-même avec `user/self/creer` |
| `tickets.delete` | `DELETE /tickets/{id}` | correctif | `ticket/delete` |

Comme avec l'API du cœur, un administrateur n'a aucune permission implicite : l'utilisateur appelant doit détenir les permissions indiquées.
En plus de la permission, chaque route contrôle l'accès à l'objet lui-même (entité, tiers d'un utilisateur externe, projets privés).

### Quelles routes sont exposées sur quelle version

`GET /emapiext/status` donne l'état exact sur votre instance. Par défaut :

| Route | 18 | 19 | 20 | 21 | 22 | 23 | 24 | 25 |
|---|---|---|---|---|---|---|---|---|
| les 13 ajouts | oui | oui | oui | oui | oui | oui | oui | oui |
| `users.signature` | 501 | 501 | oui | oui | oui | oui | oui | oui |
| `tickets.delete` | 501 | 501 | oui | oui | oui | oui | oui | 501 |

Une route de type *correctif* n'est exposée que sur les versions où la route du cœur est cassée. Ailleurs elle répond `501 Not Implemented` avec un message qui nomme la route du cœur à utiliser, par exemple `Not exposed on Dolibarr 25.0.0: fixed in core, use DELETE /tickets/{id}` :

- le `PUT /users/{id}` du cœur retire le HTML de la signature à partir de Dolibarr 20 ; en 18 et 19 il le conserve, le correctif y est donc inutile ;
- le `DELETE /tickets/{id}` du cœur plante (`Call to undefined function dol_is_dir()`) de Dolibarr 20 à 24 ; il fonctionne en 18 et 19 et est corrigé en 25.

Un administrateur peut forcer chaque route dans la page de configuration du module (*Automatique* / *Toujours actif* / *Toujours inactif*). Une route désactivée répond `501 Disabled by administrator`.

## Temps passés

Une ligne est toujours renvoyée sous cette forme :

```json
{
  "id": 349, "task_id": 303, "project_id": 39, "thirdparty_id": 538,
  "date": "2026-11-06", "datehour": "2026-11-06 12:00:00", "with_hour": 0,
  "duration": 1800, "user_id": 25, "product_id": 41, "note": "…",
  "invoice_id": null, "invoice_line_id": null
}
```

`duration` est en secondes. Une ligne sans heure (`with_hour` à 0) est enregistrée à 12:00.

```bash
# Lister (filtres : project_id, task_id, user_id, invoiced=0|1, date_start, date_end, limit ≤ 500, page)
curl -H "DOLAPIKEY: $KEY" "$URL/api/index.php/emapiext/timespent?project_id=39&invoiced=0&date_start=2026-11-01&date_end=2026-11-30"

# Créer
curl -X POST -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"task_id": 303, "date": "2026-11-05 09:30:00", "duration": 2700, "note": "Atelier", "product_id": 41}' \
  "$URL/api/index.php/emapiext/timespent"

# Modifier : seuls les champs envoyés changent
curl -X PUT -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"duration": 3600}' "$URL/api/index.php/emapiext/timespent/349"

# Lier à une facture (invoice_line_id et force sont facultatifs)
curl -X POST -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"invoice_id": 935, "invoice_line_id": 2107}' "$URL/api/index.php/emapiext/timespent/349/setinvoiced"

# Lot : tout ou rien, jusqu'à 500 identifiants
curl -X POST -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"ids": [349, 350, 351], "invoice_id": 935}' "$URL/api/index.php/emapiext/timespent/setinvoiced"
```

Règles :

- La note est enregistrée en texte brut : les balises HTML sont retirées, comme le font les écrans de Dolibarr.
- `PUT` refuse une ligne déjà facturée (`409`) ; la délier d'abord avec `setnotinvoiced`.
- `setinvoiced` accepte une facture brouillon, validée ou payée ; il refuse une facture abandonnée (`409`), une facture d'une autre entité (`403`), une ligne déjà liée à une autre facture (`409`) et, sauf `force` à 1, une facture dont le tiers n'est pas celui du projet (`409`). Un projet sans tiers est accepté.
- Un lot qui échoue sur un identifiant ne modifie rien ; le message nomme l'identifiant.

### Pourquoi pas la route du cœur ?

Le `PUT /tasks/{id}/timespent/{timespent_id}` du cœur réécrit toute la ligne : de Dolibarr 18 à 25, l'appeler sur une ligne liée à une facture **efface le lien facture** (`invoice_id` et `invoice_line_id` reviennent vides), et la note, le produit et l'utilisateur de la ligne sont écrasés s'ils ne sont pas envoyés. L'effacement du lien a été constaté sur les huit versions (18.0.8, 19.0.4, 20.0.4, 21.0.1, 22.0.4, 23.0.2, 24.0.0-beta, 25.0.0-beta) : voir le test d'intégration « core PUT … on an invoiced line ». `PUT /emapiext/timespent/{id}` ne modifie que les champs envoyés et ne touche jamais au lien.

## Documents

```bash
# Générer le PDF d'un objet (model et langcode facultatifs ; return_content=1 pour recevoir le fichier en base64)
curl -X POST -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"element": "supplier_invoice", "id": 12, "return_content": 1}' "$URL/api/index.php/emapiext/documents/build"

# Joindre un fichier à un objet
curl -X POST -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d "{\"element\": \"thirdparty\", \"id\": 538, \"filename\": \"contrat.pdf\", \"content_base64\": \"$(base64 -w0 contrat.pdf)\"}" \
  "$URL/api/index.php/emapiext/documents/attach"
```

Les deux répondent avec `modulepart` et `relative_path`, les deux valeurs attendues par le `GET /documents/download` du cœur.

| `element` | Permission d'écriture contrôlée | `build` | `attach` |
|---|---|---|---|
| `invoice` | `facture/creer` | oui | oui |
| `supplier_invoice` | `fournisseur/facture/creer` ou `supplier_invoice/creer` | oui | oui |
| `order` | `commande/creer` | oui | oui |
| `supplier_order` | `fournisseur/commande/creer` ou `supplier_order/creer` | oui | oui |
| `proposal` | `propal/creer` | oui | oui |
| `supplier_proposal` | `supplier_proposal/creer` | oui | oui |
| `contract` | `contrat/creer` | oui | oui |
| `intervention` | `ficheinter/creer` | oui | oui |
| `shipment` | `expedition/creer` | oui | oui |
| `expensereport` | `expensereport/creer`, et la note doit être la sienne ou celle d'un subordonné (ou `expensereport/writeall_advance`) | oui | oui |
| `project` | `projet/creer`, et accès en écriture au projet (utilisateur externe : projets de son tiers uniquement) | oui | oui |
| `ticket` | `ticket/write` | à partir de Dolibarr 20 | oui |
| `thirdparty` | `societe/creer` | non (`400`) | oui |

Notes :

- Le fichier va dans le répertoire que le cœur utilise pour l'objet : il apparaît donc dans l'onglet *Fichiers joints*, et il est indexé comme un envoi fait depuis l'interface.
- `build` utilise le modèle demandé, sinon celui de l'objet, sinon le modèle par défaut du module. Si la constante par défaut désigne un modèle qui n'est pas activé, le premier modèle activé est utilisé. Un nom de modèle avec un chemin est refusé : les modèles ODT ne servent que s'ils sont le modèle de l'objet ou le modèle par défaut.
- `attach` refuse les noms avec un chemin et les extensions `.php`, `.phar`, `.phtml`, `.htaccess` et `.user.ini` (`400`). Comme le cœur, il ajoute `.noexe` aux fichiers qu'un serveur web pourrait exécuter. Un fichier existant est refusé (`409`) sauf `overwrite` à 1.
- Tailles : `attach` suit la limite d'envoi de l'instance (`MAIN_UPLOAD_DOC` ; `403` si les envois sont désactivés, `413` au-delà). `build` avec `return_content` refuse les fichiers de plus de 10 Mo (`413` ; constante `EMAPIEXT_BUILD_MAX_CONTENT_SIZE`, en octets).
- Le cœur n'accorde jamais `societe/creer` à un utilisateur externe : un utilisateur externe ne peut donc pas joindre de fichier à un tiers, même le sien.

## Congés

```bash
curl -H "DOLAPIKEY: $KEY" "$URL/api/index.php/emapiext/holidays/types"            # active=1 (défaut), 0, ou -1 pour tous
curl -H "DOLAPIKEY: $KEY" "$URL/api/index.php/emapiext/holidays/balances?user_id=12"  # user_id et type_id facultatifs
```

Sans `holiday/readall`, un utilisateur ne voit que ses soldes et ceux de ses subordonnés ; un utilisateur externe est refusé.

## Correctifs

```bash
# Signature avec HTML conservé (scripts et gestionnaires d'événements retirés), Dolibarr 20 et suivantes
curl -X PUT -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"signature": "<p>Cordialement,<br><a href=\"https://example.com\">Exemple</a></p>"}' \
  "$URL/api/index.php/emapiext/users/12/signature"

# Supprimer un ticket, Dolibarr 20 à 24
curl -X DELETE -H "DOLAPIKEY: $KEY" "$URL/api/index.php/emapiext/tickets/6"
```

## Erreurs

`400` paramètre invalide (identifiant qui n'est pas un entier positif, date incorrecte, élément inconnu, module non activé…), `401` clé API incorrecte, `403` permission manquante ou objet hors de portée, `404` objet introuvable, `409` conflit (ligne déjà facturée, fichier déjà présent…), `413` fichier trop gros, `501` route non exposée sur cette version ou désactivée par l'administrateur.

Les refus (`403`, `409`) et les écritures sont journalisés dans le journal Dolibarr avec le préfixe `[EMAPIEXT]`.

## Tests

```bash
make test    # tests unitaires et php -l, sous PHP 7.4 (Docker) et le PHP local
```

Les scénarios d'intégration HTTP sont dans `tests/integration/` (voir son README) : ils s'exécutent contre une vraie instance, créent leurs données préfixées `TEST-APIEXT` et les suppriment.

## Feuille de route

Prévu pour la 1.1 : les routes de notes de frais et de congés qui manquent aux anciennes versions du cœur (lignes, validation, approbation, paiement…), et `documents/list` et `documents/download` par élément et id.

Points ouverts, tels qu'ils sont en 1.0.0 :

- `user_id` est libre à la création et à la modification d'une ligne : un utilisateur avec `projet/creer` peut saisir du temps pour n'importe quel utilisateur de l'entité.
- `GET /emapiext/status` donne les versions de PHP et de Dolibarr à tout utilisateur authentifié, utilisateurs externes compris.
- `documents/attach` demande le droit d'écriture de l'objet, comme les écrans ; il ne demande pas `ecm/upload`, que le `POST /documents/upload` du cœur exige en plus.
- Une date refusée par une règle de feuille de temps de l'instance répond `500` avec le message du cœur.

## Contribuer et sécurité

Tickets et pull requests bienvenus : voir [CONTRIBUTING.md](CONTRIBUTING.md). Signalement de faille : voir [SECURITY.md](SECURITY.md).

## Licence et auteur

GPL-3.0-or-later. Voir [LICENSE](LICENSE).

**Morgan Demoulin — [E-dem](https://www.e-dem.com/fr/produits/emapiext)**, intégrateur Dolibarr. Support commercial, installation et développements sur mesure possibles via E-dem.
