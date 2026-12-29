<template>
    <form-group-multi-check
        :id="id"
        v-bind="$attrs"
        v-model="model"
        :options="startOfWeekOptions"
        stacked
        radio
        :label="$gettext('Start of Week')"
    />
</template>

<script setup lang="ts">
import { computed } from "vue";
import FormGroupMultiCheck from "~/components/Form/FormGroupMultiCheck.vue";
import {
    FormFieldEmits,
    FormFieldProps,
    useFormField,
} from "~/components/Form/useFormField.ts";
import { SimpleFormOptionInput } from "~/functions/objectToFormOptions.ts";
import { useTranslate } from "~/vendor/gettext.ts";

type T = number | null;

const props = defineProps<
    FormFieldProps<T> & {
        id: string;
    }
>();

const emit = defineEmits<FormFieldEmits<T>>();

const { model: parentModel } = useFormField<T>(props, emit);

const model = computed<string, string | number | null>({
    get() {
        const originalValue = parentModel.value;

        if (originalValue === null) {
            return "";
        } else {
            return String(originalValue);
        }
    },
    set(newValue: string | number | null) {
        if (newValue === "" || newValue === null) {
            parentModel.value = null;
        } else {
            parentModel.value = Number(newValue);
        }
    },
});

const { $gettext } = useTranslate();

const startOfWeekOptions = computed<SimpleFormOptionInput>(() => {
    return [
        {
            text: $gettext("Prefer System Default"),
            value: "",
        },
        {
            text: $gettext("Sunday"),
            value: "0",
        },
        {
            text: $gettext("Monday"),
            value: "1",
        },
        {
            text: $gettext("Tuesday"),
            value: "2",
        },
        {
            text: $gettext("Wednesday"),
            value: "3",
        },
        {
            text: $gettext("Thursday"),
            value: "4",
        },
        {
            text: $gettext("Friday"),
            value: "5",
        },
        {
            text: $gettext("Saturday"),
            value: "6",
        },
    ];
});
</script>
