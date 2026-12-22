<x-onglets titre="💵 Paie" nom="Paie" :liens="[
    ['paie.index', 'Paies du mois', ['paie.index', 'paie.show'], ['paie.preparer', 'paie.valider']],
    ['paie.avances', 'Avances', 'paie.avances*', ['paie.preparer', 'paie.valider']],
    ['paie.reglages', 'Taux et cotisations', 'paie.reglages*', ['paie.preparer', 'paie.valider']],
    ['personnel.categories', 'Barèmes', 'personnel.categories*', ['personnel.manage', 'paie.preparer', 'paie.valider']],
    ['personnel.index', 'Agents', 'personnel.index', ['personnel.manage', 'paie.preparer', 'paie.valider']],
]" />
@include('partials._flash')
