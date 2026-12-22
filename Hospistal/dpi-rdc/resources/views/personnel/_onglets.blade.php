<x-onglets titre="🧑‍⚕️ Personnel" nom="Personnel" :liens="[
    ['personnel.index', 'Agents', ['personnel.index', 'personnel.show', 'personnel.create', 'personnel.edit'], ['personnel.manage', 'paie.preparer', 'paie.valider']],
    ['personnel.absences', 'Congés et absences', 'personnel.absences*', ['personnel.manage']],
    ['personnel.categories', 'Catégories et barèmes', 'personnel.categories*', ['personnel.manage', 'paie.preparer', 'paie.valider']],
    ['personnel.classification', 'Classification', 'personnel.classification*', ['personnel.manage', 'paie.preparer', 'paie.valider']],
    ['paie.index', 'Paie', 'paie.*', ['paie.preparer', 'paie.valider']],
]" />
@include('partials._flash')
