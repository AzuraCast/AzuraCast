<template>
    <tab
        ref="$tab"
        id="playlist_grouping"
        :label="$gettext('Playlist Grouping')"
    >
        <div class="card-body-flush">
            <div
                v-if="loading"
                class="p-5 text-center"
            >
                <div class="spinner-border" />
            </div>
            <div
                v-else
                class="row gx-1 pt-3 overflow-hidden"
            >
                <div class="col-6 d-flex flex-column playlist-grouping-column">
                    <h4 class="bg-primary text-bg-primary text-center p-3 mb-0 shadow flex-shrink-0">
                        {{ $gettext('Playlists') }}
                    </h4>

                    <nav
                        v-if="playlistBreadcrumbs.length"
                        style="--bs-breadcrumb-divider: '>';"
                        aria-label="breadcrumb"
                        class="border border-3 border-top-0 border-primary p-3 overflow-scroll flex-shrink-0"
                    >
                        <ol class="breadcrumb flex-nowrap m-0">
                            <li class="breadcrumb-item">
                                <a
                                    href="#"
                                    @click.prevent="navigateFromBreadcrumb()"
                                >
                                    <icon-ic-home />
                                </a>
                            </li>

                            <template
                                v-for="(breadcrumb, index) in playlistBreadcrumbs"
                                :key="breadcrumb.id"
                            >
                                <template v-if="index < (playlistBreadcrumbs.length - 1)">
                                    <li class="breadcrumb-item text-nowrap">
                                        <a
                                            href="#"
                                            class="text-nowrap"
                                            @click.prevent="navigateFromBreadcrumb(index + 1)"
                                        >
                                            {{ breadcrumb.name }}
                                        </a>
                                    </li>
                                </template>
                                <template v-else>
                                    <li
                                        class="breadcrumb-item text-nowrap active"
                                        aria-current="page"
                                    >
                                        <span class="text-nowrap">{{ breadcrumb.name }}</span>
                                    </li>
                                </template>
                            </template>
                        </ol>
                    </nav>

                    <ul
                        ref="$playlistList"
                        class="list-group list-group-flush shadow overflow-y-auto min-h-0"
                    >
                        <li
                            v-if="currentPlaylists.length === 0"
                            class="not-assignable"
                        >
                            <div class="p-5 text-center fs-5">
                                {{ $gettext('No playlists available') }}
                            </div>
                        </li>
                        <li
                            v-for="(item, index) in currentPlaylists"
                            :key="`${item.id}-${index}`"
                            class="list-group-item p-0"
                            :class="{active: isSelected(item), 'not-assignable': !isAssignable(item)}"
                        >
                            <label
                                class="playlist-selection-item d-block w-100 p-3"
                                :class="{selectable: isSelectable(item)}"
                            >
                                <input
                                    class="form-check-input d-none"
                                    name="selected-playlist"
                                    type="radio"
                                    :value="item"
                                    :disabled="!isSelectable(item)"
                                    v-model="selectedPlaylist"
                                />

                                <div class="d-flex">
                                    <div class="d-flex flex-column flex-grow-1 min-w-0">
                                        <span class="pr-2 fs-5">{{ item.name }}</span>

                                        <div
                                            class="text-truncate text-muted mb-3"
                                            :title="item.description ?? ''"
                                        >
                                            {{ item.description }}
                                        </div>

                                        <div class="d-flex align-items-center gap-2">
                                            <span class="badge text-bg-secondary">
                                                <div class="d-flex align-items-center">
                                                    <template v-if="item.source === PlaylistSources.Songs">
                                                        <icon-ic-library-music />
                                                        <div class="d-none d-md-block ps-2">{{ $gettext('Song-based') }}</div>
                                                    </template>
                                                    <template v-else-if="item.source === PlaylistSources.Playlists">
                                                        <icon-ic-queue-music />
                                                        <div class="d-none d-md-block ps-2">{{ $gettext('Playlist Group') }}</div>
                                                    </template>
                                                    <template v-else-if="item.source === PlaylistSources.Requests">
                                                        <icon-bi-people />
                                                        <div class="d-none d-md-block ps-2">{{ $gettext('Request Queue') }}</div>
                                                    </template>
                                                    <template v-else-if="item.source === PlaylistSources.RemoteUrl">
                                                        <icon-ic-public />
                                                        <div class="d-none d-md-block ps-2">{{ $gettext('Remote URL') }}</div>
                                                    </template>
                                                </div>
                                            </span>

                                            <span
                                                v-if="item.source === PlaylistSources.Songs"
                                                class="badge bg-primary rounded-pill"
                                                v-text="item.num_songs"
                                            />
                                            <span
                                                v-else-if="item.source === PlaylistSources.Playlists"
                                                class="badge bg-primary rounded-pill"
                                                v-text="item.playlists.length"
                                            />
                                        </div>
                                    </div>

                                    <div
                                        v-if="hasButtons(item)"
                                        class="btn-group-vertical ms-3 align-self-center"
                                    >
                                        <button
                                            v-if="isAssignable(item)"
                                            type="button"
                                            :title="$gettext('Add to selected playlist group')"
                                            class="btn btn-primary"
                                            :disabled="saving"
                                            @click="doAssign(item)"
                                        >
                                            <icon-ic-drive-file-move />
                                        </button>

                                        <button
                                            v-if="item.source === PlaylistSources.Playlists"
                                            type="button"
                                            :title="$gettext('Enter playlist group')"
                                            class="btn btn-secondary"
                                            @click="enterPlaylistGroup(item)"
                                        >
                                            <icon-bi-folder />
                                        </button>
                                    </div>
                                </div>
                            </label>
                        </li>
                    </ul>
                </div>

                <div class="col-6 d-flex flex-column playlist-grouping-column">
                    <h4 class="bg-primary text-bg-primary text-center p-3 mb-0 shadow flex-shrink-0">
                        {{ $gettext('Playlist Contents') }}
                    </h4>
                    <div
                        v-if="selectedPlaylist !== undefined"
                        class="selected-playlist-details border border-3 border-top-0 border-primary p-3 shadow-lg flex-shrink-0"
                    >
                        <div class="d-flex flex-grow-1 justify-content-between align-items-start">
                            <span class="pr-2 fs-5">{{ selectedPlaylist.name }}</span>

                            <span
                                v-if="selectedPlaylist.source === PlaylistSources.Songs"
                                class="badge bg-primary rounded-pill"
                                v-text="selectedPlaylist.num_songs"
                            />
                            <span
                                v-else-if="selectedPlaylist.source === PlaylistSources.Playlists"
                                class="badge bg-primary rounded-pill"
                                v-text="selectedPlaylist.playlists.length"
                            />
                        </div>

                        <div
                            class="text-truncate text-muted mb-3"
                            :title="selectedPlaylist.description ?? ''"
                        >
                            {{ selectedPlaylist.description }}
                        </div>

                        <div class="d-flex flex-wrap gap-2">
                            <span class="badge text-bg-primary">
                                <template v-if="selectedPlaylist.source === PlaylistSources.Songs">
                                    {{ $gettext('Song-based') }}
                                </template>
                                <template v-else-if="selectedPlaylist.source === PlaylistSources.Playlists">
                                    {{ $gettext('Playlist Group') }}
                                </template>
                                <template v-else>
                                    {{ $gettext('Remote URL') }}
                                </template>
                            </span>
                            <span
                                v-if="!selectedPlaylist.is_enabled"
                                class="badge text-bg-danger"
                            >
                                {{ $gettext('Disabled') }}
                            </span>
                            <span
                                v-if="selectedPlaylist.is_jingle"
                                class="badge text-bg-primary"
                            >
                                {{ $gettext('Jingle Mode') }}
                            </span>
                            <span
                                v-if="selectedPlaylist.order === PlaylistOrders.Sequential"
                                class="badge text-bg-info"
                            >
                                {{ $gettext('Sequential') }}
                            </span>
                            <span
                                v-if="selectedPlaylist.schedule_items.length > 0"
                                class="badge text-bg-info"
                            >
                                {{ $gettext('Scheduled') }}
                            </span>
                            <span class="badge text-bg-secondary">
                                <template v-if="selectedPlaylist.type === PlaylistTypes.Standard">
                                    {{ $gettext('General Rotation') }} ({{ selectedPlaylist.weight }})<br>
                                </template>
                                <template v-else-if="selectedPlaylist.type === PlaylistTypes.OncePerXSongs">
                                    {{
                                        $gettext(
                                            'Once per %{songs} Songs',
                                            {songs: selectedPlaylist.play_per_songs}
                                        )
                                    }}
                                </template>
                                <template v-else-if="selectedPlaylist.type === PlaylistTypes.OncePerXMinutes">
                                    {{
                                        $gettext(
                                            'Once per %{minutes} Minutes',
                                            {minutes: selectedPlaylist.play_per_minutes}
                                        )
                                    }}
                                </template>
                                <template v-else-if="selectedPlaylist.type === PlaylistTypes.OncePerHour">
                                    {{
                                        $gettext(
                                            'Once per Hour (at %{minute})',
                                            {minute: selectedPlaylist.play_per_hour_minute}
                                        )
                                    }}
                                </template>
                                <template v-else>
                                    {{ $gettext('Custom') }}
                                </template>
                            </span>
                            <span
                                v-if="selectedPlaylist.include_in_on_demand"
                                class="badge text-bg-info"
                            >
                                {{ $gettext('On-Demand') }}
                            </span>
                        </div>
                    </div>

                    <ul
                        ref="$playlistContents"
                        class="list-group list-group-flush shadow overflow-y-auto min-h-0"
                    >
                        <li
                            v-if="selectedPlaylist === undefined"
                            class="no-drag"
                        >
                            <div class="p-5 text-center fs-5">
                                {{ $gettext('No playlist selected') }}
                            </div>
                        </li>

                        <li
                            v-else-if="selectedPlaylist.source === PlaylistSources.Songs && selectedPlaylist.num_songs === 0"
                            class="no-drag"
                        >
                            <div class="p-5 text-center fs-5">
                                {{ $gettext('No songs available') }}
                            </div>
                        </li>

                        <li
                            v-else-if="selectedPlaylist.source === PlaylistSources.Playlists && selectedPlaylist.playlists.length === 0"
                            class="no-drag"
                        >
                            <div class="p-5 text-center fs-5">
                                {{ $gettext('No playlists assigned') }}
                            </div>
                        </li>

                        <li
                            v-else-if="selectedPlaylist.source === PlaylistSources.Songs"
                            class="list-group-item no-drag"
                        >
                            <div class="p-3 text-center text-muted">
                                {{ $gettext('%{count} songs in this playlist.', {count: selectedPlaylist.num_songs}) }}
                            </div>
                        </li>

                        <li
                            v-else-if="selectedPlaylist.source === PlaylistSources.Playlists"
                            v-for="(member, index) in playlistMembers"
                            :key="`${selectedPlaylist.id}-${member.id}-${index}`"
                            class="list-group-item"
                            :class="{'no-drag': !isReorderable}"
                        >
                            <div class="d-flex">
                                <div class="d-flex flex-column flex-grow-1 min-w-0 gap-2">
                                    <div class="d-flex flex-grow-1 justify-content-between align-items-start">
                                        <span class="d-flex flex-column flex-grow-1 gap-2 pe-2 fs-5 align-items-start">
                                            {{ member.name }}

                                            <span
                                                v-if="!member.is_enabled"
                                                class="badge text-bg-danger fs-6"
                                            >
                                                {{ $gettext('Disabled') }}
                                            </span>
                                        </span>

                                        <button
                                            type="button"
                                            class="btn btn-sm btn-danger"
                                            :title="$gettext('Remove from group')"
                                            :disabled="saving"
                                            @click="doRemove(index)"
                                        >
                                            <icon-ic-delete />
                                        </button>
                                    </div>

                                    <div class="d-flex flex-column flex-md-row justify-content-between gap-2 mb-2">
                                        <form-group-field
                                            :id="`consecutive-plays-${index}`"
                                            class="col-12 col-md-6 col-xl-4 col-xxl-3"
                                            :model-value="member.consecutive_plays"
                                            @update:model-value="doUpdateConsecutivePlays(index, $event)"
                                            input-type="number"
                                            :input-attrs="{min: '0', disabled: saving || member.play_full_cycle}"
                                            :label="$gettext('Consecutive Plays')"
                                        />

                                        <form-group-select
                                            :id="`allowed-requests-${index}`"
                                            class="col-12 col-md-6 col-xl-4 col-xxl-3"
                                            :model-value="member.allowed_requests"
                                            @update:model-value="doUpdateAllowedRequests(index, $event)"
                                            :options="getAllowedRequestsOptions(member)"
                                            :disabled="saving"
                                            :label="$gettext('Allowed Requests')"
                                        />
                                    </div>

                                    <div
                                        v-if="isFullCyclePlayable(member)"
                                        class="mb-2"
                                    >
                                        <form-group-checkbox
                                            :id="`play-full-cycle-${index}`"
                                            :model-value="member.play_full_cycle"
                                            @update:model-value="doUpdatePlayFullCycle(index, $event)"
                                            :input-attrs="{disabled: saving}"
                                            :label="member.source === PlaylistSources.Requests
                                                ? $gettext('Play all available requests before advancing')
                                                : $gettext('Play fully before advancing')"
                                        />
                                    </div>

                                    <div
                                        v-if="supportsPreserveQueueOnRecursiveReset(member)"
                                        class="mb-2"
                                    >
                                        <form-group-checkbox
                                            :id="`preserve-queue-on-recursive-reset-${index}`"
                                            :model-value="member.preserve_queue_on_recursive_reset"
                                            @update:model-value="doUpdatePreserveQueueOnRecursiveReset(member.id, $event)"
                                            :input-attrs="{
                                                disabled: saving,
                                                'aria-describedby': isExemptElsewhere(member)
                                                    ? `preserve-queue-on-recursive-reset-${index}-description`
                                                    : undefined,
                                            }"
                                        >
                                            <template #label>
                                                {{ member.source === PlaylistSources.Playlists
                                                    ? $gettext('Exempt group and members from nested reset')
                                                    : $gettext('Exempt from nested reset') }}

                                                <span
                                                    v-if="isExemptElsewhere(member)"
                                                    class="text-info ms-1"
                                                    aria-hidden="true"
                                                    :title="getExemptElsewhereDescription(member)"
                                                >
                                                    <icon-bi-exclamation-circle-fill :class="IconSize.Small" />
                                                </span>
                                            </template>
                                        </form-group-checkbox>

                                        <span
                                            v-if="isExemptElsewhere(member)"
                                            :id="`preserve-queue-on-recursive-reset-${index}-description`"
                                            class="visually-hidden"
                                        >
                                            {{ getExemptElsewhereDescription(member) }}
                                        </span>
                                    </div>

                                    <div class="d-flex justify-content-between align-items-center">
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="badge text-bg-secondary">
                                                <div class="d-flex align-items-center">
                                                    <template v-if="member.source === PlaylistSources.Songs">
                                                        <icon-ic-library-music />
                                                        <div class="d-none d-md-block ps-2">{{ $gettext('Song-based') }}</div>
                                                    </template>
                                                    <template v-else-if="member.source === PlaylistSources.Playlists">
                                                        <icon-ic-queue-music />
                                                        <div class="d-none d-md-block ps-2">{{ $gettext('Playlist Group') }}</div>
                                                    </template>
                                                    <template v-else-if="member.source === PlaylistSources.Requests">
                                                        <icon-bi-people />
                                                        <div class="d-none d-md-block ps-2">{{ $gettext('Request Queue') }}</div>
                                                    </template>
                                                    <template v-else-if="member.source === PlaylistSources.RemoteUrl">
                                                        <icon-ic-public />
                                                        <div class="d-none d-md-block ps-2">{{ $gettext('Remote URL') }}</div>
                                                    </template>
                                                </div>
                                            </span>

                                            <span
                                                v-if="member.source === PlaylistSources.Songs"
                                                class="badge bg-primary rounded-pill"
                                                v-text="member.num_songs"
                                            />
                                            <span
                                                v-else-if="member.source === PlaylistSources.Playlists"
                                                class="badge bg-primary rounded-pill"
                                                v-text="member.playlists.length"
                                            />
                                        </div>

                                        <div
                                            v-if="isReorderable"
                                            class="btn-group btn-group-sm"
                                        >
                                            <button
                                                v-if="index + 1 < playlistMembers.length"
                                                type="button"
                                                class="btn btn-secondary"
                                                :title="$gettext('Move to Bottom')"
                                                :disabled="saving"
                                                @click.prevent="doMoveToBottom(index)"
                                            >
                                                <icon-bi-chevron-bar-down />
                                            </button>
                                            <button
                                                v-if="index + 1 < playlistMembers.length"
                                                type="button"
                                                class="btn btn-primary"
                                                :title="$gettext('Move Down')"
                                                :disabled="saving"
                                                @click.prevent="doMoveDown(index)"
                                            >
                                                <icon-bi-chevron-down />
                                            </button>
                                            <button
                                                v-if="index > 0"
                                                type="button"
                                                class="btn btn-primary"
                                                :title="$gettext('Move Up')"
                                                :disabled="saving"
                                                @click.prevent="doMoveUp(index)"
                                            >
                                                <icon-bi-chevron-up />
                                            </button>
                                            <button
                                                v-if="index > 0"
                                                type="button"
                                                class="btn btn-secondary"
                                                :title="$gettext('Move to Top')"
                                                :disabled="saving"
                                                @click.prevent="doMoveToTop(index)"
                                            >
                                                <icon-bi-chevron-bar-up />
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </tab>
</template>

<script setup lang="ts">
import { useDebounceFn } from "@vueuse/core";
import { computed, ref, useTemplateRef, watch } from "vue";
import { useDraggable } from "vue-draggable-plus";
import Tab from "~/components/Common/Tab.vue";
import { useNotify } from "~/components/Common/Toasts/useNotify.ts";
import FormGroupCheckbox from "~/components/Form/FormGroupCheckbox.vue";
import FormGroupField from "~/components/Form/FormGroupField.vue";
import FormGroupSelect from "~/components/Form/FormGroupSelect.vue";
import {
    PlaylistGroupAllowedRequests,
    PlaylistOrders,
    PlaylistSources,
    PlaylistTypes,
} from "~/entities/ApiInterfaces.ts";
import {
    type PlaylistBreadcrumb,
    type StationPlaylistEnriched,
    type StationPlaylistGroupMemberEnriched,
} from "~/entities/StationPlaylist.ts";
import { IconSize } from "~/functions/icons.ts";
import { useAxios } from "~/vendor/axios";
import { useTranslate } from "~/vendor/gettext";
import IconBiChevronBarDown from "~icons/bi/chevron-bar-down";
import IconBiChevronBarUp from "~icons/bi/chevron-bar-up";
import IconBiChevronDown from "~icons/bi/chevron-down";
import IconBiChevronUp from "~icons/bi/chevron-up";
import IconBiExclamationCircleFill from "~icons/bi/exclamation-circle-fill";
import IconBiFolder from "~icons/bi/folder";
import IconBiPeople from "~icons/bi/people";
import IconIcDelete from "~icons/ic/baseline-delete";
import IconIcDriveFileMove from "~icons/ic/baseline-drive-file-move";
import IconIcHome from "~icons/ic/baseline-home";
import IconIcLibraryMusic from "~icons/ic/baseline-library-music";
import IconIcPublic from "~icons/ic/baseline-public";
import IconIcQueueMusic from "~icons/ic/baseline-queue-music";

interface NestedResetExemption {
    group: StationPlaylistEnriched;
    subgroup:
        | StationPlaylistEnriched
        | StationPlaylistGroupMemberEnriched
        | null;
}

interface NestedMembership {
    playlistGroup: StationPlaylistEnriched;
    member: StationPlaylistGroupMemberEnriched;
}

const props = defineProps<{
    listUrl: string;
}>();

const $tab = useTemplateRef<InstanceType<typeof Tab>>("$tab");
const $playlistList = useTemplateRef<HTMLUListElement>("$playlistList");
const $playlistContents = useTemplateRef<HTMLUListElement>("$playlistContents");

watch(
    () => $tab.value?.isActive,
    (isActive) => {
        if (isActive) {
            void loadPlaylists();
        }
    },
);

const { $gettext } = useTranslate();
const { axios } = useAxios();
const { notifySuccess, notifyError } = useNotify();

const loading = ref<boolean>(true);
const saving = ref<boolean>(false);
const playlists = ref<StationPlaylistEnriched[]>([]);
const currentPlaylists = ref<StationPlaylistEnriched[]>([]);
const playlistBreadcrumbs = ref<PlaylistBreadcrumb[]>([]);
const selectedPlaylist = ref<StationPlaylistEnriched | undefined>(undefined);
const playlistMembers = ref<StationPlaylistGroupMemberEnriched[]>([]);

watch(selectedPlaylist, (playlist, previousPlaylist) => {
    playlistMembers.value =
        playlist?.source === PlaylistSources.Playlists
            ? [...playlist.playlists]
            : [];

    if (playlist?.id !== previousPlaylist?.id) {
        debouncedSaveMembers.flush();
        $playlistContents.value?.scrollTo({ top: 0 });
    }
});

watch($playlistList, (element) => {
    if (element === null) {
        return;
    }

    useDraggable($playlistList, currentPlaylists, {
        group: {
            name: "playlist-grouping",
            pull: "clone",
            put: false,
        },
        filter: ".not-assignable",
        sort: false,
        clone: (playlist: StationPlaylistEnriched) => ({
            ...playlist,
            weight: 0,
            consecutive_plays: 0,
            play_full_cycle: false,
            preserve_queue_on_recursive_reset: false,
            allowed_requests: PlaylistGroupAllowedRequests.Any,
        }),
    });
});

watch($playlistContents, (element) => {
    if (element === null) {
        return;
    }

    useDraggable($playlistContents, playlistMembers, {
        group: {
            name: "playlist-grouping",
            put: true,
        },
        filter: ".no-drag",
        preventOnFilter: false,
        onEnd() {
            void saveMembersForSelected(playlistMembers.value);
        },
        onAdd() {
            void saveMembersForSelected(playlistMembers.value);
        },
    });
});

/**
 * Since all playlists that are assigned to a StationPlaylist are returned as
 * their StationPlaylistGroup (id, name, weight) we need to enrich those to
 * have their full StationPlaylist forms available for easier handling.
 */
const buildTree = (
    raw: StationPlaylistEnriched[],
): StationPlaylistEnriched[] => {
    const map = new Map<number, StationPlaylistEnriched>(
        raw.map((playlist) => [playlist.id, playlist]),
    );

    for (const playlist of raw) {
        if (
            playlist.source !== PlaylistSources.Playlists ||
            !Array.isArray(playlist.playlists)
        ) {
            continue;
        }

        playlist.playlists = playlist.playlists
            .map((member) => {
                const fullPlaylist = map.get(member.id);
                return fullPlaylist
                    ? {
                          ...fullPlaylist,
                          weight: member.weight,
                          consecutive_plays: member.consecutive_plays ?? 0,
                          play_full_cycle: member.play_full_cycle ?? false,
                          preserve_queue_on_recursive_reset:
                              member.preserve_queue_on_recursive_reset ?? false,
                          allowed_requests:
                              member.allowed_requests ??
                              PlaylistGroupAllowedRequests.Any,
                      }
                    : {
                          ...member,
                          play_full_cycle: member.play_full_cycle ?? false,
                          preserve_queue_on_recursive_reset:
                              member.preserve_queue_on_recursive_reset ?? false,
                          allowed_requests:
                              member.allowed_requests ??
                              PlaylistGroupAllowedRequests.Any,
                          description: "",
                          type: "default",
                          is_jingle: false,
                          order: "shuffle",
                          play_per_songs: 0,
                          play_per_minutes: 0,
                          play_per_hour_minute: 0,
                          include_in_on_demand: false,
                          schedule_items: [],
                          is_enabled: true,
                          links: { self: "" },
                      };
            })
            .sort((a, b) => a.weight - b.weight);
    }

    return raw;
};

const fetchAndBuildPlaylists = async (): Promise<void> => {
    const { data } = await axios.get(props.listUrl, {
        params: { internal: true, rowCount: -1 },
    });

    const items: StationPlaylistEnriched[] =
        (data.rows as StationPlaylistEnriched[]) ?? [];

    playlists.value = buildTree(items);
};

const resolveCurrentPlaylistsByCreadcrumbs = (
    breadcrumbs: PlaylistBreadcrumb[],
): StationPlaylistEnriched[] => {
    if (breadcrumbs.length === 0) {
        return [...playlists.value];
    }

    let currentPlaylists = playlists.value;
    for (const breadcrumb of breadcrumbs) {
        const breadcrumpPlaylist = currentPlaylists.find(
            (playlist) => playlist.id === breadcrumb.id,
        );

        if (breadcrumpPlaylist?.source !== PlaylistSources.Playlists) {
            continue;
        }

        const resolvedPlaylists = breadcrumpPlaylist.playlists.map((member) =>
            playlists.value.find((playlist) => playlist.id === member.id),
        );

        if (resolvedPlaylists.some((playlist) => !playlist)) {
            notifyError($gettext("Failed to resolve playlist in group."));
            return currentPlaylists;
        }

        currentPlaylists = resolvedPlaylists as StationPlaylistEnriched[];
    }

    return currentPlaylists;
};

const loadPlaylists = async () => {
    loading.value = true;
    selectedPlaylist.value = undefined;
    playlistBreadcrumbs.value = [];

    try {
        await fetchAndBuildPlaylists();
        currentPlaylists.value = [...playlists.value];
    } catch {
        notifyError($gettext("Failed to load playlists."));
    } finally {
        loading.value = false;
    }
};

const navigateFromBreadcrumb = (breadcrumbIndex: number = 0): void => {
    playlistBreadcrumbs.value.splice(breadcrumbIndex);
    currentPlaylists.value = resolveCurrentPlaylistsByCreadcrumbs(
        playlistBreadcrumbs.value,
    );

    $playlistList.value?.scrollTo({ top: 0 });
};

const enterPlaylistGroup = (playlist: StationPlaylistEnriched): void => {
    const resolvedPlaylists = playlist.playlists.map((member) =>
        playlists.value.find((fullPlaylist) => fullPlaylist.id === member.id),
    );

    if (resolvedPlaylists.some((playlist) => !playlist)) {
        notifyError($gettext("Failed to resolve playlist in group."));
        return;
    }

    currentPlaylists.value = resolvedPlaylists as StationPlaylistEnriched[];

    $playlistList.value?.scrollTo({ top: 0 });

    playlistBreadcrumbs.value.push({
        id: playlist.id,
        name: playlist.name,
    });
};

const isSelected = (playlist: StationPlaylistEnriched): boolean =>
    playlist.id === selectedPlaylist.value?.id;

const isSelectable = (playlist: StationPlaylistEnriched): boolean =>
    [PlaylistSources.Songs, PlaylistSources.Playlists].includes(
        playlist.source,
    ) && !isSelected(playlist);

const isAssignable = (playlist: StationPlaylistEnriched): boolean => {
    if (selectedPlaylist.value?.source !== PlaylistSources.Playlists) {
        return false;
    }

    if (
        ![
            PlaylistSources.Songs,
            PlaylistSources.Requests,
            PlaylistSources.Playlists,
        ].includes(playlist.source)
    ) {
        return false;
    }

    if (
        playlistBreadcrumbs.value.some(
            (breadcrump) => breadcrump.id === selectedPlaylist.value!.id,
        )
    ) {
        return false;
    }

    return playlist.id !== selectedPlaylist.value.id;
};

const hasButtons = (playlist: StationPlaylistEnriched): boolean =>
    isAssignable(playlist) || playlist.source === PlaylistSources.Playlists;

const isReorderable = computed<boolean>(
    () => selectedPlaylist.value?.order === PlaylistOrders.Sequential,
);

const saveMembersForSelected = async (
    members: StationPlaylistGroupMemberEnriched[],
): Promise<void> => {
    debouncedSaveMembers.cancel();

    await saveMembers(selectedPlaylist.value, members);
};

const debouncedSaveMembers = useDebounceFn(
    (
        group: StationPlaylistEnriched | undefined,
        members: StationPlaylistGroupMemberEnriched[],
    ) => {
        return saveMembers(group, members);
    },
    1500,
);

const saveMembers = async (
    group: StationPlaylistEnriched | undefined,
    members: StationPlaylistGroupMemberEnriched[],
): Promise<void> => {
    if (!group?.links.members) {
        return;
    }

    saving.value = true;
    try {
        await axios.put(group.links.members, {
            members: members.map((member, index) => ({
                id: member.id,
                weight: index + 1,
                consecutive_plays: member.consecutive_plays ?? 0,
                play_full_cycle: member.play_full_cycle ?? false,
                preserve_queue_on_recursive_reset:
                    member.preserve_queue_on_recursive_reset ?? false,
                allowed_requests:
                    member.allowed_requests ?? PlaylistGroupAllowedRequests.Any,
            })),
        });

        await fetchAndBuildPlaylists();

        const selectedPlaylistId = selectedPlaylist.value?.id;

        currentPlaylists.value = resolveCurrentPlaylistsByCreadcrumbs(
            playlistBreadcrumbs.value,
        );

        selectedPlaylist.value = playlists.value.find((playlist) => {
            return playlist.id === selectedPlaylistId;
        });

        notifySuccess($gettext("Playlist group updated."));
    } catch {
        notifyError($gettext("Failed to update playlist group."));
    } finally {
        saving.value = false;
    }
};

const doAssign = async (playlist: StationPlaylistEnriched): Promise<void> => {
    const group = selectedPlaylist.value;
    if (!group || group.source !== PlaylistSources.Playlists) {
        return;
    }

    const newMember: StationPlaylistGroupMemberEnriched = {
        id: playlist.id,
        name: playlist.name,
        weight: group.playlists.length + 1,
        consecutive_plays: 0,
        play_full_cycle: false,
        preserve_queue_on_recursive_reset: false,
        allowed_requests: PlaylistGroupAllowedRequests.Any,
        source: playlist.source,
        order: playlist.order,
        backend_options: playlist.backend_options ?? [],
        num_songs: playlist.num_songs,
        is_enabled: playlist.is_enabled,
        playlists: playlist.playlists,
    };

    await saveMembersForSelected([...playlistMembers.value, newMember]);
};

const doRemove = async (index: number): Promise<void> => {
    const updated = [...playlistMembers.value];
    updated.splice(index, 1);

    await saveMembersForSelected(updated);
};

const doMoveUp = async (index: number): Promise<void> => {
    const updated = [...playlistMembers.value];
    const item = updated.splice(index, 1)[0];
    updated.splice(index - 1, 0, item);

    await saveMembersForSelected(updated);
};

const doMoveDown = async (index: number): Promise<void> => {
    const updated = [...playlistMembers.value];
    const item = updated.splice(index, 1)[0];
    updated.splice(index + 1, 0, item);

    await saveMembersForSelected(updated);
};

const doMoveToTop = async (index: number): Promise<void> => {
    const updated = [...playlistMembers.value];
    const item = updated.splice(index, 1)[0];
    updated.splice(0, 0, item);

    await saveMembersForSelected(updated);
};

const doMoveToBottom = async (index: number): Promise<void> => {
    const updated = [...playlistMembers.value];
    const item = updated.splice(index, 1)[0];
    updated.splice(updated.length, 0, item);

    await saveMembersForSelected(updated);
};

const doUpdateConsecutivePlays = (
    index: number,
    value: number | null,
): void => {
    const consecutivePlays = Math.max(0, value ?? 0);

    const updated = [...playlistMembers.value];
    updated[index] = { ...updated[index], consecutive_plays: consecutivePlays };
    playlistMembers.value = updated;

    void debouncedSaveMembers(selectedPlaylist.value, updated);
};

const isFullCyclePlayable = (
    member: StationPlaylistGroupMemberEnriched,
): boolean => {
    const source = member.source as PlaylistSources;

    return (
        source === PlaylistSources.Requests ||
        (source === PlaylistSources.Songs &&
            !(member.backend_options ?? []).includes("merge") &&
            [PlaylistOrders.Sequential, PlaylistOrders.Shuffle].includes(
                member.order as PlaylistOrders,
            ))
    );
};

const doUpdatePlayFullCycle = (index: number, value: boolean | null): void => {
    const playFullCycle = value ?? false;

    const updated = [...playlistMembers.value];
    updated[index] = {
        ...updated[index],
        play_full_cycle: playFullCycle,
        consecutive_plays: updated[index].consecutive_plays,
    };
    playlistMembers.value = updated;

    void debouncedSaveMembers(selectedPlaylist.value, updated);
};

const supportsPreserveQueueOnRecursiveReset = (
    member: StationPlaylistGroupMemberEnriched,
): boolean => {
    return [PlaylistSources.Songs, PlaylistSources.Playlists].includes(
        member.source as PlaylistSources,
    );
};

const doUpdatePreserveQueueOnRecursiveReset = (
    memberId: number,
    value: boolean | null,
): void => {
    const updated = playlistMembers.value.map((member) => {
        if (member.id !== memberId) {
            return member;
        }

        return {
            ...member,
            preserve_queue_on_recursive_reset: value ?? false,
        };
    });
    playlistMembers.value = updated;

    void debouncedSaveMembers(selectedPlaylist.value, updated);
};

const isExemptElsewhere = (
    member: StationPlaylistGroupMemberEnriched,
): boolean => {
    return (
        !member.preserve_queue_on_recursive_reset &&
        nestedResetExemptionsByMemberId.value.has(member.id)
    );
};

const getExemptElsewhereDescription = (
    member: StationPlaylistGroupMemberEnriched,
): string => {
    const exemptions =
        nestedResetExemptionsByMemberId.value.get(member.id) ?? [];

    if (exemptions.length === 1) {
        return getSingleExemptionDescription(exemptions[0]);
    }

    return [
        $gettext(
            "Already exempt in these groups, so its queue is kept whenever one of them is reset:",
        ),
        ...exemptions.map((exemption) => {
            return `- ${getExemptionListEntry(exemption)}`;
        }),
    ].join("\n");
};

const getSingleExemptionDescription = (
    exemption: NestedResetExemption,
): string => {
    if (exemption.subgroup === null) {
        return $gettext(
            'Already exempt in "%{group}", so its queue is kept whenever that group is reset.',
            { group: exemption.group.name },
        );
    }

    if (isSelectedGroup(exemption.group)) {
        return $gettext(
            'Already exempt through "%{subgroup}", so its queue is kept whenever this group is reset.',
            { subgroup: exemption.subgroup.name },
        );
    }

    return $gettext(
        'Already exempt in "%{group}" through "%{subgroup}", so its queue is kept whenever that group is reset.',
        {
            group: exemption.group.name,
            subgroup: exemption.subgroup.name,
        },
    );
};

const getExemptionListEntry = (exemption: NestedResetExemption): string => {
    if (exemption.subgroup === null) {
        return `"${exemption.group.name}"`;
    }

    if (isSelectedGroup(exemption.group)) {
        return $gettext('This group through "%{subgroup}"', {
            subgroup: exemption.subgroup.name,
        });
    }

    return $gettext('"%{group}" through "%{subgroup}"', {
        group: exemption.group.name,
        subgroup: exemption.subgroup.name,
    });
};

const nestedResetExemptionsByMemberId = computed(() => {
    const exemptionsByMemberId = new Map<number, NestedResetExemption[]>();

    for (const playlistGroup of playlistGroupsById.value.values()) {
        for (const [memberId, exemption] of getNestedResetExemptionsOfGroup(
            playlistGroup,
        )) {
            exemptionsByMemberId.set(memberId, [
                ...(exemptionsByMemberId.get(memberId) ?? []),
                exemption,
            ]);
        }
    }

    return exemptionsByMemberId;
});

const getNestedResetExemptionsOfGroup = (
    playlistGroup: StationPlaylistEnriched,
): Map<number, NestedResetExemption> => {
    const exemptionsByMemberId = new Map<number, NestedResetExemption>();

    for (const membership of getNestedMemberships(playlistGroup)) {
        const member = membership.member;

        if (!member.preserve_queue_on_recursive_reset) {
            continue;
        }

        if (membership.playlistGroup.id === playlistGroup.id) {
            exemptionsByMemberId.set(member.id, {
                group: playlistGroup,
                subgroup: null,
            });
        } else if (!exemptionsByMemberId.has(member.id)) {
            exemptionsByMemberId.set(member.id, {
                group: playlistGroup,
                subgroup: membership.playlistGroup,
            });
        }

        for (const nestedMemberId of getNestedMemberIds(member.id)) {
            if (!exemptionsByMemberId.has(nestedMemberId)) {
                exemptionsByMemberId.set(nestedMemberId, {
                    group: playlistGroup,
                    subgroup: member,
                });
            }
        }
    }

    return exemptionsByMemberId;
};

const getNestedMemberIds = (playlistGroupId: number): number[] => {
    const playlistGroup = playlistGroupsById.value.get(playlistGroupId);

    if (playlistGroup === undefined) {
        return [];
    }

    return getNestedMemberships(playlistGroup).map((membership) => {
        return membership.member.id;
    });
};

const getNestedMemberships = (
    playlistGroup: StationPlaylistEnriched,
): NestedMembership[] => {
    const nestedMemberships: NestedMembership[] = [];
    const visitedGroupIds = new Set<number>([playlistGroup.id]);
    const pendingGroups = [playlistGroup];

    for (let index = 0; index < pendingGroups.length; index++) {
        const group = pendingGroups[index];

        for (const member of getMembersIncludingUnsavedChanges(group)) {
            nestedMemberships.push({
                playlistGroup: group,
                member: member,
            });

            const memberGroup = playlistGroupsById.value.get(member.id);

            if (memberGroup !== undefined && !visitedGroupIds.has(member.id)) {
                visitedGroupIds.add(member.id);
                pendingGroups.push(memberGroup);
            }
        }
    }

    return nestedMemberships;
};

const getMembersIncludingUnsavedChanges = (
    playlistGroup: StationPlaylistEnriched,
): StationPlaylistGroupMemberEnriched[] => {
    return isSelectedGroup(playlistGroup)
        ? playlistMembers.value
        : playlistGroup.playlists;
};

const isSelectedGroup = (playlistGroup: StationPlaylistEnriched): boolean => {
    return playlistGroup.id === selectedPlaylist.value?.id;
};

const playlistGroupsById = computed(() => {
    return new Map(
        playlists.value
            .filter((playlist) => {
                return playlist.source === PlaylistSources.Playlists;
            })
            .map((playlistGroup) => {
                return [playlistGroup.id, playlistGroup];
            }),
    );
});

const getAllowedRequestsOptions = (
    member: StationPlaylistGroupMemberEnriched,
) => {
    const options: Record<string, string> = {
        [PlaylistGroupAllowedRequests.Any]: $gettext("Any (Default)"),
    };

    if (
        [PlaylistSources.Songs, PlaylistSources.Playlists].includes(
            member.source as PlaylistSources,
        )
    ) {
        options[PlaylistGroupAllowedRequests.Playlist] = $gettext(
            "Playlist Media Only",
        );
    }

    options[PlaylistGroupAllowedRequests.None] = $gettext("None");

    return options;
};

const doUpdateAllowedRequests = (index: number, value: string | null): void => {
    const updated = [...playlistMembers.value];
    updated[index] = {
        ...updated[index],
        allowed_requests: (value ??
            PlaylistGroupAllowedRequests.Any) as PlaylistGroupAllowedRequests,
    };
    playlistMembers.value = updated;

    void debouncedSaveMembers(selectedPlaylist.value, updated);
};
</script>

<style lang="scss" scoped>
$playlist-grouping-column-min-height: 20rem;
$playlist-grouping-column-viewport-offset: 21rem;

.playlist-grouping-column {
    max-height: max(
        $playlist-grouping-column-min-height,
        calc(100vh - #{$playlist-grouping-column-viewport-offset})
    );
}

.breadcrumb-item + .breadcrumb-item::before {
    float: none;
}

.selected-playlist-details {
    background-color: var(--bs-secondary-bg);
}

.list-group-item.active {
    background-color: var(--bs-secondary-bg);
    background-image: linear-gradient(to bottom, rgba(0, 0, 0, .12), rgba(0, 0, 0, .12));
    border-color: var(--bs-list-group-border-color);
    color: var(--bs-heading-color);
}

.playlist-selection-item.selectable {
    cursor: pointer;

    &:hover {
        background-image: linear-gradient(to bottom, rgba(0, 0, 0, .12), rgba(0, 0, 0, .12));
    }
}

.list-group-item:not(.no-drag) {
    cursor: grab;
}

.min-w-0 {
    min-width: 0;
}

.min-h-0 {
    min-height: 0;
}

.sortable-ghost {
    opacity: 0.4;
}
</style>
