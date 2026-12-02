'use strict';

const teacherSearch = document.querySelector('#ste-teacher-search');
const teacherRows = Array.from(document.querySelectorAll('#ste-teachers [data-teacher]'));
const noTeacherResults = document.querySelector('#ste-teacher-no-results');

function normalizeTeacherName(value) {
    return value.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLocaleLowerCase('pt-BR').trim();
}

teacherSearch?.addEventListener('input', () => {
    const search = normalizeTeacherName(teacherSearch.value);
    let matches = 0;
    for (const row of teacherRows) {
        const matchesName = normalizeTeacherName(row.dataset.teacher).includes(search);
        row.hidden = !matchesName;
        matches += Number(matchesName);
    }
    noTeacherResults.hidden = matches > 0 || teacherRows.length === 0;
});
