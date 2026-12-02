# ADR 0000 : Simplicité et responsabilités claires

**Statut : acceptée**  
**Date : 2026-11-06**

## Contexte

Un framework réutilisable doit rester compréhensible, robuste et maintenable.

## Décision

- Répondre aux besoins réels, sans anticiper des scénarios hypothétiques.
- Préférer les mécanismes natifs et éprouvés.
- Justifier toute abstraction et toute complexité ajoutée.
- Séparer strictement outillage, runtime et métier.
- Préserver données, qualité et documentation.

## Justification

Une solution simple n’est acceptable que si elle est fiable et testable.

## Conséquences

Chaque évolution doit rester lisible, documentée et cohérente avec les ADR existantes.

## Portabilité / Portability (01/12/2026)

FR : le socle doit être accessible aux débutants et portable entre systèmes, serveurs HTTP et hébergements. Les capacités réelles sont vérifiées ; aucun CT client ne dicte les dépendances obligatoires du framework. Voir [ADR 0013](0013-portabilite-maintenance-native.md).

EN: the framework must be beginner-friendly and portable across operating systems, HTTP servers and hosting models. Verify actual hosting capabilities; a client CT never dictates mandatory framework dependencies. See [ADR 0013](0013-portabilite-maintenance-native.md).
