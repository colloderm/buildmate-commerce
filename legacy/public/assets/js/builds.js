/**
 * 저장한 견적 화면 도우미 (5단계 Task 10, CI4 /builder/s/{토큰}·/builder/saved).
 * - [data-copy] 버튼: 공유 주소를 클립보드에 복사. 클립보드를 쓸 수 없는 브라우저(HTTP 시연 등)에서는 버튼을 숨긴 채 둔다
 *   → JS 없이도 공유 화면의 읽기 전용 주소 칸이나 견적 이름 링크로 주소를 얻을 수 있다
 * - form[data-confirm]: 지우기 전에 한 번 묻는다 (지우면 공유 주소도 열리지 않으므로)
 */
(function () {
    if (navigator.clipboard) {
        document.querySelectorAll('[data-copy]').forEach(function (button) {
            var label = button.textContent;
            button.hidden = false;
            button.addEventListener('click', function () {
                navigator.clipboard.writeText(button.dataset.copy).then(function () {
                    button.textContent = '복사했습니다';
                    setTimeout(function () { button.textContent = label; }, 2000);
                });
            });
        });
    }
    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.dataset.confirm)) {
                event.preventDefault();
            }
        });
    });
})();
