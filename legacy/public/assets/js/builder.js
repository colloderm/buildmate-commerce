/*
 * PC 견적 화면 (5단계 Task 9, CI4 Views/builder/index.php가 불러온다).
 * 부품 칸을 바꾸면 같은 GET 폼을 바로 보낸다 → 서버가 다시 검사해 그린다 (계산은 서버 한 곳, 화면에 같은 규칙을 두 번 두지 않는다).
 * JS가 없으면 "검사하기" 버튼으로 똑같이 동작한다. 고르지 않은 칸은 주소에서 빼 공유 링크를 깔끔하게 둔다 (filter-form.js와 같은 방식).
 */
document.querySelectorAll('.builder-form').forEach((form) => {
    form.querySelector('.builder-apply').hidden = true;
    form.addEventListener('change', () => form.requestSubmit());
    form.addEventListener('formdata', (event) => {
        for (const [key, value] of [...event.formData]) {
            if (value === '') {
                event.formData.delete(key);
            }
        }
    });
});
