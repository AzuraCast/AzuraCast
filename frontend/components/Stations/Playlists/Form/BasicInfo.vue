<template>
    <tab
        id="basic_info"
        :label="$gettext('Basic Info')"
        :item-header-class="tabClass"
    >
        <div class="row g-3 mb-3">
            <form-group-field
                id="form_edit_name"
                class="col-md-6"
                :field="r$.name"
                :label="$gettext('Playlist Name')"
            />

            <form-group-checkbox
                id="form_edit_is_enabled"
                class="col-md-6"
                :field="r$.is_enabled"
                :label="$gettext('Enable')"
                :description="$gettext('If disabled, the playlist will not be included in radio playback, but can still be managed.')"
            />

            <form-group-field
                id="form_edit_description"
                class="col-md-12"
                :field="r$.description"
                input-type="textarea"
                :label="$gettext('Description')"
                :description="$gettext('An optional description to help identify this playlist.')"
            />

            <form-group-multi-check
                id="edit_form_source"
                class="col-md-12"
                :field="r$.source"
                :options="sourceOptions"
                stacked
                radio
                :label="$gettext('Source')"
            />
        </div>

        <section
            v-if="form.source === 'songs'"
            class="card mb-3"
            role="region"
        >
            <div class="card-header text-bg-primary">
                <h2 class="card-title">
                    {{ $gettext('Song-Based Playlist') }}
                </h2>
            </div>
            <div class="card-body">
                <div class="row g-3 mb-3">
                    <form-group-checkbox
                        id="form_edit_avoid_duplicates"
                        class="col-md-6"
                        :field="r$.avoid_duplicates"
                        :label="$gettext('Avoid Duplicate Artists/Titles')"
                    >
                        <template #description>
                            {{
                                $gettext('Whether the AutoDJ should attempt to avoid duplicate artists and track titles when playing media from this playlist.')
                            }}
                            <template v-if="langAvoidDuplicatesGroupHint">
                                <br>
                                <span class="text-warning-emphasis">
                                    {{ langAvoidDuplicatesGroupHint }}
                                </span>
                            </template>
                        </template>
                    </form-group-checkbox>

                    <form-group-checkbox
                        id="form_edit_include_in_on_demand"
                        class="col-md-6"
                        :field="r$.include_in_on_demand"
                        :label="$gettext('Include in On-Demand Player')"
                        :description="$gettext('If this station has on-demand streaming and downloading enabled, only songs that are in playlists with this setting enabled will be visible.')"
                    />

                    <form-group-checkbox
                        id="form_edit_include_in_requests"
                        class="col-md-6"
                        :field="r$.include_in_requests"
                        :label="$gettext('Allow Requests from This Playlist')"
                        :description="$gettext('If requests are enabled for your station, users will be able to request media that is on this playlist.')"
                    />

                    <form-group-checkbox
                        id="form_edit_is_jingle"
                        class="col-md-6"
                        :field="r$.is_jingle"
                        :description="$gettext('Enable this setting to prevent metadata from being sent to the AutoDJ for files in this playlist. This is useful if the playlist contains jingles or bumpers.')"
                    >
                        <template #label>
                            {{ $gettext('Hide Metadata from Listeners ("Jingle Mode")') }}
                        </template>
                    </form-group-checkbox>

                    <form-group-multi-check
                        id="edit_form_type"
                        class="col-md-6"
                        :field="r$.type"
                        :options="typeOptions"
                        stacked
                        radio
                        :label="$gettext('Playlist Type')"
                    >
                        <template #description>
                            <a
                                href="/docs/user-guide/playlists/advanced/"
                                target="_blank"
                            >
                                {{ $gettext('Learn about Advanced Playlists') }}
                            </a>
                        </template>
                    </form-group-multi-check>

                    <form-group-multi-check
                        id="edit_form_order"
                        class="col-md-6"
                        :field="r$.order"
                        :options="orderOptions"
                        stacked
                        radio
                        :label="$gettext('Song Playback Order')"
                    />

                    <form-group-checkbox
                        v-if="form.order !== 'random'"
                        id="form_edit_preserve_queue_on_restart"
                        class="col-md-6"
                        :field="r$.preserve_queue_on_restart"
                        :label="$gettext('Keep Queue on Restart')"
                        :description="$gettext('Enable this setting to prevent the playlists internal queue from being reset on station restarts or configuration rewrites.')"
                    />
                </div>

                <playlist-rotation-fieldsets />
            </div>
        </section>

        <section
            v-if="form.source === 'playlists'"
            class="card mb-3"
            role="region"
        >
            <div class="card-header text-bg-primary">
                <h2 class="card-title">
                    {{ $gettext('Playlist Group Playlist') }}
                </h2>
            </div>
            <div class="card-body">
                <div class="row g-3 mb-3">
                    <form-group-multi-check
                        id="edit_form_type"
                        class="col-md-6"
                        :field="r$.type"
                        :options="typeOptions.filter((option) => option.value !== 'custom')"
                        stacked
                        radio
                        :label="$gettext('Playlist Type')"
                    />

                    <form-group-multi-check
                        id="edit_form_order"
                        class="col-md-6"
                        :field="r$.order"
                        :options="orderOptions"
                        stacked
                        radio
                        :label="$gettext('Song Playback Order')"
                    />

                    <form-group-checkbox
                        id="form_edit_avoid_duplicates"
                        class="col-md-6"
                        :field="r$.avoid_duplicates"
                        :label="$gettext('Avoid Duplicate Artists/Titles')"
                    >
                        <template #description>
                            {{
                                $gettext('Whether the AutoDJ should attempt to avoid duplicate artists and track titles across all member playlists in this group.')
                            }}
                            <template v-if="langAvoidDuplicatesGroupHint">
                                <br>
                                <span class="text-warning-emphasis">
                                    {{ langAvoidDuplicatesGroupHint }}
                                </span>
                            </template>
                        </template>
                    </form-group-checkbox>

                    <form-group-checkbox
                        v-if="form.order !== 'random'"
                        id="form_edit_preserve_queue_on_restart"
                        class="col-md-6"
                        :field="r$.preserve_queue_on_restart"
                        :label="$gettext('Keep Queue on Restart')"
                        :description="$gettext('Enable this setting to prevent the playlists internal queue from being reset on station restarts or configuration rewrites.')"
                    />
                </div>

                <playlist-rotation-fieldsets />
            </div>
        </section>

        <section
            v-if="form.source === PlaylistSources.RemoteUrl"
            class="card mb-3"
            role="region"
        >
            <div class="card-header text-bg-primary">
                <h2 class="card-title">
                    {{ $gettext('Remote URL Playlist') }}
                </h2>
            </div>

            <div class="card-body">
                <div class="row g-3 mb-3">
                    <form-group-field
                        id="form_edit_remote_url"
                        class="col-md-6"
                        :field="r$.remote_url"
                        :label="$gettext('Remote URL')"
                    />

                    <form-group-multi-check
                        id="edit_form_remote_type"
                        class="col-md-6"
                        :field="r$.remote_type"
                        :options="remoteTypeOptions"
                        stacked
                        radio
                        :label="$gettext('Remote URL Type')"
                    />

                    <form-group-field
                        id="form_edit_remote_play_minutes"
                        class="col-md-6"
                        :field="r$.remote_play_minutes"
                        input-type="number"
                        :input-attrs="{ min: '1', max: '1440' }"
                        :label="$gettext('Play Length (Minutes)')"
                        :description="$gettext('How long the remote URL plays for. A scheduled General Rotation playlist plays until its scheduled time ends.')"
                    />

                    <form-group-multi-check
                        id="edit_form_type"
                        class="col-md-6"
                        :field="r$.type"
                        :options="typeOptions"
                        stacked
                        radio
                        :label="$gettext('Playlist Type')"
                    >
                        <template #description>
                            <a
                                href="/docs/user-guide/playlists/#advanced-playlists"
                                target="_blank"
                            >
                                {{ $gettext('Learn about Advanced Playlists') }}
                            </a>
                        </template>
                    </form-group-multi-check>
                </div>

                <div
                    v-if="remoteConnectionNote !== null"
                    class="alert alert-info"
                >
                    {{ remoteConnectionNote }}
                </div>

                <playlist-rotation-fieldsets />
            </div>
        </section>
        <section
            v-if="form.source === 'requests'"
            class="card mb-3"
            role="region"
        >
            <div class="card-header text-bg-primary">
                <h2 class="card-title">
                    {{ $gettext('Request Queue Playlist') }}
                </h2>
            </div>
            <div class="card-body">
                <p class="card-text">
                    {{
                        $gettext('This playlist will play songs that listeners have requested. When this playlist\'s slot is reached and no requests are pending, the AutoDJ will skip to the next eligible playlist.')
                    }}
                </p>
            </div>
        </section>
    </tab>
</template>

<script setup lang="ts">
import { storeToRefs } from "pinia";
import { computed } from "vue";
import Tab from "~/components/Common/Tab.vue";
import FormGroupCheckbox from "~/components/Form/FormGroupCheckbox.vue";
import FormGroupField from "~/components/Form/FormGroupField.vue";
import FormGroupMultiCheck from "~/components/Form/FormGroupMultiCheck.vue";
import { useStationsPlaylistsForm } from "~/components/Stations/Playlists/Form/form.ts";
import PlaylistRotationFieldsets from "~/components/Stations/Playlists/Form/PlaylistRotationFieldsets.vue";
import { usePlaylistOptions } from "~/components/Stations/Playlists/playlistOptions.ts";
import {
    PlaylistRemoteTypes,
    PlaylistSources,
    PlaylistTypes,
} from "~/entities/ApiInterfaces.ts";
import { useFormTabClass } from "~/functions/useFormTabClass.ts";
import { useStationData } from "~/functions/useStationQuery.ts";
import { useTranslate } from "~/vendor/gettext";

const props = withDefaults(
    defineProps<{
        avoidsDuplicatesThroughGroups?: boolean;
    }>(),
    {
        avoidsDuplicatesThroughGroups: false,
    },
);

const { r$, form } = storeToRefs(useStationsPlaylistsForm());

const stationData = useStationData();

const tabClass = useFormTabClass(computed(() => r$.value.$groups.basicInfoTab));

const { $gettext } = useTranslate();

const { sourceOptions, typeOptions, orderOptions } = usePlaylistOptions();

const langAvoidDuplicatesGroupHint = computed(() => {
    if (form.value.avoid_duplicates || !props.avoidsDuplicatesThroughGroups) {
        return null;
    }

    return $gettext(
        'Duplicates are still avoided when this playlist plays through a group marked "%{badge}" on the "%{tab}" tab.',
        {
            badge: $gettext("Avoids Duplicates"),
            tab: $gettext("Memberships"),
        },
    );
});

const remoteConnectionNote = computed(() => {
    if (form.value.type === PlaylistTypes.Advanced) {
        return $gettext(
            "Liquidsoap keeps an Advanced remote URL connected while your custom code does not play it.",
        );
    }

    if (stationData.value.useManualAutoDj) {
        return $gettext(
            "This station uses Manual AutoDJ mode. Liquidsoap only connects to a scheduled remote URL or one set to Once per Hour while it plays. With any other type it stays connected between plays and may start with a few seconds of old audio.",
        );
    }

    return null;
});

const remoteTypeOptions = [
    {
        value: PlaylistRemoteTypes.Stream,
        text: $gettext("Icecast/Shoutcast Stream URL"),
    },
    {
        value: PlaylistRemoteTypes.Playlist,
        text: $gettext("Playlist (M3U/PLS) URL"),
    },
    {
        value: PlaylistRemoteTypes.Other,
        text: $gettext("Other Remote URL (File, HLS, etc.)"),
    },
];
</script>
