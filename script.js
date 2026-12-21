document.querySelectorAll('[data-open-modal]').forEach((button) => {
    button.addEventListener('click', () => {
        const type = button.dataset.openModal;
        const modal = document.getElementById(`${type}Modal`);
        if (modal) {
            modal.classList.add('open');
            const firstField = modal.querySelector('input:not([type="hidden"]), select');
            if (firstField) {
                window.setTimeout(() => firstField.focus(), 50);
            }
        }
    });
});

document.querySelectorAll('[data-close-modal]').forEach((button) => {
    button.addEventListener('click', () => {
        button.closest('.modal-backdrop').classList.remove('open');
    });
});

document.querySelectorAll('.modal-backdrop').forEach((backdrop) => {
    backdrop.addEventListener('click', (event) => {
        if (event.target === backdrop) {
            backdrop.classList.remove('open');
        }
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        document.querySelectorAll('.modal-backdrop.open').forEach((modal) => {
            modal.classList.remove('open');
        });
    }
});

const menuButton = document.querySelector('.menu-button');
const sidebar = document.querySelector('.sidebar');

if (menuButton && sidebar) {
    menuButton.addEventListener('click', () => {
        sidebar.classList.toggle('open');
    });
}
