<template>
  <label ref="root" class="search-select" :class="{ 'field-span-2': span === 2 }">
    <span class="search-select-label">
      {{ label }}
      <span v-if="required" class="required-mark">*</span>
    </span>

    <div class="search-select-control-wrap">
      <input
        ref="inputRef"
        v-model="search"
        :class="['search-select-control', { 'is-invalid': error }]"
        type="text"
        autocomplete="off"
        role="combobox"
        :aria-expanded="open"
        :aria-controls="listboxId"
        :aria-activedescendant="activeOptionId"
        :placeholder="placeholderText"
        :disabled="disabled"
        @focus="openList"
        @click="openAgain"
        @keydown="handleKeydown"
        @input="handleInput"
      />
      <button v-if="modelValue && !disabled && !required" class="search-select-clear" type="button" aria-label="Clear selection" title="Clear" @click.prevent="clearSelection">
        &times;
      </button>
      <span v-else-if="!disabled" class="search-select-caret" aria-hidden="true"></span>

      <!-- On the page itself, so that no card, table or popup can cut the list off. -->
      <teleport to="body">
      <div v-if="open && !disabled" :id="listboxId" ref="listRef" class="search-select-menu" role="listbox" :style="place" @mousedown.prevent>
        <button
          v-for="(option, index) in filteredOptions"
          :id="`${listboxId}-option-${index}`"
          :key="optionValue(option)"
          type="button"
          class="search-select-option"
          :class="{ active: index === activeIndex, selected: isSelected(option) }"
          role="option"
          :aria-selected="isSelected(option)"
          @mousedown.prevent="selectOption(option)"
        >
          <span>{{ optionLabel(option) }}</span>
          <small v-if="optionSubtext(option)">{{ optionSubtext(option) }}</small>
        </button>
        <div v-if="!filteredOptions.length" class="search-select-empty">No results found</div>
        <div v-if="matches.length > filteredOptions.length" class="search-select-empty">{{ matches.length - filteredOptions.length }} more: type to narrow.</div>
      </div>
      </teleport>
    </div>

    <small v-if="error" class="search-select-error">{{ error }}</small>
    <small v-if="purposeHint" class="search-select-hint">{{ purposeHint }}</small>
  </label>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
  modelValue: { type: [String, Number, null], default: '' },
  label: { type: String, required: true },
  options: { type: Array, default: () => [] },
  optionValueKey: { type: String, default: 'id' },
  optionLabelKey: { type: String, default: 'name' },
  optionSubtextKey: { type: String, default: '' },
  placeholder: { type: String, default: '' },
  selectPlaceholder: { type: String, default: 'Select' },
  hint: { type: String, default: '' },
  error: { type: String, default: '' },
  required: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
  span: { type: Number, default: 1 },
  allowCustom: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'selected']);
defineExpose({ focus: () => inputRef.value?.focus() });

const root = ref(null);
const inputRef = ref(null);
const listRef = ref(null);
const place = ref({});
// Where the list goes: under the box, or above it when there is more room there.
const position = () => {
  const box = inputRef.value?.getBoundingClientRect();
  if (!box) return;
  const width = Math.min(Math.max(box.width, 340), window.innerWidth - 16);
  const below = window.innerHeight - box.bottom - 12;
  const up = below < 220 && box.top > below;
  place.value = {
    left: `${Math.max(8, Math.min(box.left, window.innerWidth - width - 8))}px`,
    width: `${width}px`,
    maxHeight: `${Math.max(140, Math.min(300, up ? box.top - 12 : below))}px`,
    ...(up ? { bottom: `${window.innerHeight - box.top + 6}px` } : { top: `${box.bottom + 6}px` }),
  };
};
const open = ref(false);
const search = ref('');
const activeIndex = ref(-1);
const listboxId = `search-select-${Math.random().toString(36).slice(2)}`;

const optionValue = (option = {}) => option?.[props.optionValueKey] ?? option?.value ?? option?.id ?? '';
const optionLabel = (option = {}) => option?.[props.optionLabelKey] ?? option?.label ?? option?.name ?? '';
const optionSubtext = (option = {}) => props.optionSubtextKey ? (option?.[props.optionSubtextKey] ?? '') : '';

const selectedOption = computed(() => props.options.find((option) => String(optionValue(option)) === String(props.modelValue)) || null);
const placeholderText = computed(() => props.disabled ? props.selectPlaceholder : (props.placeholder || props.selectPlaceholder));
// A very long list is not drawn at once; typing finds the rest.
const filteredOptions = computed(() => matches.value.slice(0, 100));
const matches = computed(() => {
  const term = search.value.trim().toLowerCase();
  if (!term || selectedOption.value?.[props.optionLabelKey] === search.value) return props.options;

  // Words may be apart: "joshi vineeta" finds "Smt Vineeta Joshi".
  const words = term.split(/\s+/);
  return props.options.filter((option) => {
    const text = `${optionLabel(option)} ${optionSubtext(option)}`.toLowerCase();

    return words.every((word) => text.includes(word)) || String(optionValue(option)).toLowerCase() === term;
  });
});
const activeOptionId = computed(() => activeIndex.value >= 0 ? `${listboxId}-option-${activeIndex.value}` : undefined);
// Only show helper text when a page passes an explicit hint. The old auto-generated filler text made every field taller
// and misaligned form rows.
const purposeHint = computed(() => props.hint || '');

const syncSearchToSelection = () => {
  search.value = selectedOption.value ? optionLabel(selectedOption.value) : (props.allowCustom && props.modelValue ? String(props.modelValue) : '');
};

const openList = () => {
  if (props.disabled) return;
  open.value = true;
  activeIndex.value = filteredOptions.value.findIndex((option) => isSelected(option));
  // The chosen name is selected, so that typing starts a new search.
  if (selectedOption.value) nextTick(() => inputRef.value?.select());
};

const openAgain = () => { if (!open.value) openList(); };

const closeList = () => {
  open.value = false;
  activeIndex.value = -1;
  syncSearchToSelection();
};

const isSelected = (option) => String(optionValue(option)) === String(props.modelValue);

const selectOption = (option) => {
  emit('update:modelValue', optionValue(option));
  emit('selected', option);
  open.value = false;
  activeIndex.value = -1;
  search.value = optionLabel(option);
};

const handleInput = () => {
  openList();
  if (props.allowCustom) {
    emit('update:modelValue', search.value);
  }
};

const clearSelection = () => {
  emit('update:modelValue', '');
  emit('selected', null);
  search.value = '';
  open.value = true;
  nextTick(() => inputRef.value?.focus());
};

const scrollActiveIntoView = () => {
  nextTick(() => {
    listRef.value?.querySelector('.search-select-option.active')?.scrollIntoView({ block: 'nearest' });
  });
};

const handleKeydown = (event) => {
  if (event.key === 'Escape') {
    closeList();
    return;
  }

  if (!open.value && ['ArrowDown', 'ArrowUp'].includes(event.key)) {
    event.preventDefault();
    openList();
    return;
  }

  if (event.key === 'ArrowDown') {
    event.preventDefault();
    activeIndex.value = activeIndex.value < filteredOptions.value.length - 1 ? activeIndex.value + 1 : 0;
    scrollActiveIntoView();
  }

  if (event.key === 'ArrowUp') {
    event.preventDefault();
    activeIndex.value = activeIndex.value > 0 ? activeIndex.value - 1 : filteredOptions.value.length - 1;
    scrollActiveIntoView();
  }

  if (event.key === 'Enter' && open.value) {
    event.preventDefault();
    const option = filteredOptions.value[activeIndex.value];
    if (option) {
      selectOption(option);
    } else if (props.allowCustom && search.value.trim()) {
      emit('update:modelValue', search.value.trim());
      closeList();
    }
  }

  if (event.key === 'Tab') {
    if (props.allowCustom && search.value.trim()) {
      emit('update:modelValue', search.value.trim());
    }
    closeList();
  }
};

const handleDocumentClick = (event) => {
  if (!root.value?.contains(event.target) && !listRef.value?.contains(event.target)) closeList();
};
const follow = () => { if (open.value) position(); };
// The list stays with its box while the page or a popup scrolls.
watch(open, (isOpen) => {
  const change = isOpen ? 'addEventListener' : 'removeEventListener';
  window[change]('scroll', follow, true);
  window[change]('resize', follow);
  if (isOpen) { position(); nextTick(position); }
});

watch(() => props.modelValue, syncSearchToSelection);
watch(() => props.options, syncSearchToSelection, { deep: true });
watch(search, () => {
  if (open.value) activeIndex.value = filteredOptions.value.length ? 0 : -1;
});

onMounted(() => {
  syncSearchToSelection();
  document.addEventListener('mousedown', handleDocumentClick);
});

onBeforeUnmount(() => {
  window.removeEventListener('scroll', follow, true);
  window.removeEventListener('resize', follow);
  document.removeEventListener('mousedown', handleDocumentClick);
});
</script>

<style scoped>
.search-select {
  display: block;
  min-width: 0;
  position: relative;
  width: 100%;
}

.search-select-label {
  color: #344159;
  display: block;
  font-size: 12px;
  font-weight: 700;
  margin-bottom: 5px;
}

.required-mark {
  color: #dc2626;
  display: inline;
  font-weight: 900;
  margin-left: 3px;
}

.search-select-control-wrap {
  position: relative;
}

.search-select-control {
  background: #fff;
  border: 1px solid #d8e0eb;
  border-radius: 9px;
  color: #17233b;
  font-family: inherit;
  font-size: 13px;
  font-weight: 500;
  min-height: 38px;
  outline: none;
  overflow: hidden;
  padding: 8px 34px 8px 10px;
  text-overflow: ellipsis;
  transition: border-color .15s ease, box-shadow .15s ease;
  width: 100%;
}

.search-select-control::placeholder {
  color: #a0a9b8;
}

.search-select-control:focus {
  border-color: #2457d6;
  box-shadow: 0 0 0 3px rgba(36, 87, 214, .1);
}

.search-select-control.is-invalid {
  background: #fffafa;
  border-color: #dc2626;
  color: #7f1d1d;
}

.search-select-control:disabled {
  background: #f5f7fb;
  color: #69758a;
  cursor: not-allowed;
}

.search-select-clear {
  align-items: center;
  background: #eef2f7;
  border: 0;
  border-radius: 999px;
  color: #64748b;
  cursor: pointer;
  display: inline-flex;
  font-size: 12px;
  font-weight: 900;
  height: 22px;
  justify-content: center;
  position: absolute;
  right: 8px;
  top: 8px;
  width: 22px;
}

.search-select-clear:hover {
  background: #dfe6f0;
  color: #17233b;
}

.search-select-caret {
  border-bottom: 2px solid #8591a5;
  border-right: 2px solid #8591a5;
  height: 7px;
  pointer-events: none;
  position: absolute;
  right: 14px;
  top: 13px;
  transform: rotate(45deg);
  width: 7px;
}

.search-select-menu {
  align-content: start;
  background: #fff;
  border: 1px solid #d8e0eb;
  border-radius: 9px;
  box-shadow: 0 18px 42px rgba(16, 24, 40, .16);
  display: grid;
  overflow: auto;
  position: fixed;
  z-index: 3000;
}

.search-select-option {
  background: #fff;
  border: 0;
  border-bottom: 1px solid #edf1f5;
  border-radius: 0;
  color: #27344c;
  cursor: pointer;
  display: grid;
  gap: 3px;
  justify-items: start;
  min-height: 36px;
  padding: 8px 12px;
  text-align: left;
}

.search-select-option span {
  font-size: 13px;
  font-weight: 600;
}

.search-select-option small {
  color: #7b879c;
  font-size: 11px;
  font-weight: 650;
}

.search-select-option.active,
.search-select-option:hover {
  background: #edf4ff;
  color: #1d4ed8;
}

.search-select-option.selected span {
  color: #2457d6;
}

.search-select-empty {
  color: #7b879c;
  font-size: 12px;
  font-weight: 750;
  padding: 13px 12px;
}

.search-select-error {
  color: #dc2626;
  display: block;
  font-size: 11px;
  font-weight: 800;
  line-height: 1.4;
  margin-top: 6px;
}

.search-select-hint {
  color: #7b879c;
  display: block;
  font-size: 11px;
  font-weight: 650;
  line-height: 1.4;
  margin-top: 6px;
}

.field-span-2 {
  grid-column: span 2;
}

@media (max-width: 720px) {
  .field-span-2 {
    grid-column: span 1;
  }
}
</style>
