<template>
    <form-fieldset v-show="form.type === PlaylistTypes.Standard">
        <template #label>
            {{ $gettext('General Rotation') }}
        </template>

        <div class="row g-3">
            <form-group-select
                id="form_edit_weight"
                class="col-md-12"
                :field="r$.weight"
                :options="weightOptions"
                :label="$gettext('Playlist Weight')"
                :description="$gettext('Playlists with larger number weights (i.e. 25) play more frequently than playlists with smaller number weights (i.e. 1).')"
            />
        </div>
    </form-fieldset>

    <form-fieldset v-show="form.type === PlaylistTypes.OncePerXSongs">
        <template #label>
            {{ $gettext('Once per x Songs') }}
        </template>

        <div class="row g-3">
            <form-group-field
                id="form_edit_play_per_songs"
                class="col-md-12"
                :field="r$.play_per_songs"
                input-type="number"
                :input-attrs="{min: '0', max: '150'}"
                :label="$gettext('Number of Songs Between Plays')"
                :description="$gettext('This playlist will play every $x songs, where $x is specified here.')"
            />
        </div>
    </form-fieldset>

    <form-fieldset v-show="form.type === PlaylistTypes.OncePerXMinutes">
        <template #label>
            {{ $gettext('Once per x Minutes') }}
        </template>

        <div class="row g-3">
            <form-group-field
                id="form_edit_play_per_minutes"
                class="col-md-12"
                :field="r$.play_per_minutes"
                input-type="number"
                :input-attrs="{min: '0', max: '360'}"
                :label="$gettext('Number of Minutes Between Plays')"
                :description="$gettext('This playlist will play every $x minutes, where $x is specified here.')"
            />
        </div>
    </form-fieldset>

    <form-fieldset v-show="form.type === PlaylistTypes.OncePerHour">
        <template #label>
            {{ $gettext('Once per Hour') }}
        </template>

        <div class="row g-3">
            <form-group-field
                id="form_edit_play_per_hour_minute"
                class="col-md-12"
                :field="r$.play_per_hour_minute"
                input-type="number"
                :input-attrs="{min: '0', max: '59'}"
                :label="$gettext('Minute of Hour to Play')"
                :description="$gettext('Specify the minute of every hour that this playlist should play.')"
            />
        </div>
    </form-fieldset>
</template>

<script setup lang="ts">
import { map, range } from "es-toolkit/compat";
import { storeToRefs } from "pinia";
import FormFieldset from "~/components/Form/FormFieldset.vue";
import FormGroupField from "~/components/Form/FormGroupField.vue";
import FormGroupSelect from "~/components/Form/FormGroupSelect.vue";
import { useStationsPlaylistsForm } from "~/components/Stations/Playlists/Form/form.ts";
import { PlaylistTypes } from "~/entities/ApiInterfaces.ts";

const { r$, form } = storeToRefs(useStationsPlaylistsForm());

const weightOptions = map(range(1, 26), (val) => {
    return {
        value: val,
        text: String(val),
    };
});
</script>
