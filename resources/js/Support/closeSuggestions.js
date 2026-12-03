import { onMounted, onUnmounted } from 'vue';

// A search suggestion list closes on Escape or on a click outside the box it belongs to.
export const closeSuggestions = (listSelector, close) => {
    const outside = (event) => {
        const list = document.querySelector(listSelector);
        if (list && !list.parentElement.contains(event.target)) close();
    };
    const escape = (event) => {
        if (event.key !== 'Escape' || !document.querySelector(listSelector)) return;
        event.stopPropagation();
        close();
    };
    onMounted(() => {
        document.addEventListener('pointerdown', outside);
        document.addEventListener('keydown', escape, true);
    });
    onUnmounted(() => {
        document.removeEventListener('pointerdown', outside);
        document.removeEventListener('keydown', escape, true);
    });
};
