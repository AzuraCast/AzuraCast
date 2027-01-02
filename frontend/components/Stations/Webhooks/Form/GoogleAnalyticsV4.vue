<template>
    <tab
        :label="title"
        :item-header-class="tabClass"
    >
        <div class="row g-3">
            <form-group-field
                id="form_config_api_secret"
                class="col-md-6"
                :field="r$.config.api_secret"
                :label="$gettext('Measurement Protocol API Secret')"
                :description="strApiSecretDesc"
            />

            <form-group-field
                id="form_config_measurement_id"
                class="col-md-6"
                :field="r$.config.measurement_id"
                :label="$gettext('Measurement ID')"
                :description="strMeasurementIdDesc"
            />
        </div>
    </tab>
</template>

<script setup lang="ts">
import { required } from "@regle/rules";
import { storeToRefs } from "pinia";
import { Ref } from "vue";
import Tab from "~/components/Common/Tab.vue";
import FormGroupField from "~/components/Form/FormGroupField.vue";
import { WebhookComponentProps } from "~/components/Stations/Webhooks/EditModal.vue";
import { useStationsWebhooksForm } from "~/components/Stations/Webhooks/Form/form.ts";
import {
    WebhookRecordCommon,
    WebhookRecordGoogleAnalyticsV4,
} from "~/entities/Webhooks.ts";
import { useFormTabClass } from "~/functions/useFormTabClass.ts";
import { useTranslate } from "~/vendor/gettext.ts";
import { useAppScopedRegle } from "~/vendor/regle.ts";

defineProps<WebhookComponentProps>();

const { form } = storeToRefs(useStationsWebhooksForm());

const { r$ } = useAppScopedRegle(
    form as Ref<WebhookRecordCommon & WebhookRecordGoogleAnalyticsV4>,
    {
        config: {
            api_secret: { required },
            measurement_id: { required },
        },
    },
    {
        namespace: "station-webhooks",
    },
);

const tabClass = useFormTabClass(r$);

const { $gettext } = useTranslate();

const strApiSecretDesc = $gettext(
    'This can be generated in the "Events" section for a measurement.',
);

const strMeasurementIdDesc = $gettext(
    'A unique identifier (i.e. "G-A1B2C3D4") for this measurement stream.',
);
</script>
