/*
 * 상품 목록 스펙 필터 칸 (5단계 Task 6, CI4 Views/products/index.php가 불러온다).
 * - 체크 상자·구간을 고르면 바로 적용한다 (같은 GET 폼을 보낸다). JS가 없으면 "적용" 버튼으로 똑같이 동작한다.
 * - 좁은 화면(900px 이하)에서는 필터 칸을 처음에 접어 둔다: 고른 조건은 결과 위 칩으로 보이므로 목록을 먼저 보여 준다.
 */
document.querySelectorAll('.filter-form').forEach((form) => {
    form.querySelector('.filter-apply').hidden = true;
    form.addEventListener('change', () => form.requestSubmit());
    // Leave empty values ("제한 없음") out of the address: the server ignores them anyway; this keeps shared links clean
    form.addEventListener('formdata', (event) => {
        for (const [key, value] of [...event.formData]) {
            if (value === '') {
                event.formData.delete(key);
            }
        }
    });
});

const filterBox = document.querySelector('details.filters');
if (filterBox && window.matchMedia('(max-width: 900px)').matches) {
    filterBox.open = false;
}
