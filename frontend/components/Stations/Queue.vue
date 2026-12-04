<template>
    <card-page :title="$gettext('Upcoming Song Queue')">
        <template #actions>
            <button
                type="button"
                class="btn btn-danger"
                @click="doClear()"
            >
                <icon-ic-remove/>

                <span>
                    {{ $gettext('Clear Upcoming Song Queue') }}
                </span>
            </button>
        </template>

        <data-table
            id="station_queue"
            :fields="fields"
            :provider="listItemProvider"
            :hide-on-loading="false"
        >
            <template #cell(actions)="row">
                <div class="btn-group btn-group-sm">
                    <button
                        v-if="row.item.log"
                        type="button"
                        class="btn btn-primary"
                        @click.prevent="doShowLogs(row.item.log)"
                    >
                        {{ $gettext('Logs') }}
                    </button>
                    <button
                        v-if="!row.item.sent_to_autodj"
                        type="button"
                        class="btn btn-danger"
                        @click.prevent="doDelete(row.item.links.self)"
                    >
                        {{ $gettext('Delete') }}
                    </button>
                </div>
            </template>
            <template #cell(song_title)="row">
                <div v-if="row.item.song.title">
                    <b>{{ row.item.song.title }}</b><br>
                    {{ row.item.song.artist }}
                </div>
                <div v-else>
                    {{ row.item.song.text }}
                </div>
                <small
                    v-if="row.item.autodj_custom_uri"
                    class="text-muted text-break d-block"
                >
                    {{ row.item.autodj_custom_uri }}
                </small>
            </template>
            <template #cell(played_at)="row">
                {{ formatTimestampAsTime(row.item.played_at) }}<br>
                <small>{{ formatTimestampAsRelative(row.item.played_at) }}</small>
            </template>
            <template #cell(source)="row">
                <div v-if="row.item.is_request">
                    {{ $gettext('Listener Request') }}
                </div>
                <div v-else-if="row.item.playlist">
                    <playlist-source-badge
                        :chain="row.item.playlist_chain"
                        :playlist-name="row.item.playlist"
                        :source="row.item.playlist_source"
                    />
                </div>
            </template>
        </data-table>
    </card-page>

    <queue-logs-modal ref="$logsModal" />
</template>

<script setup lang="ts">
import { useTemplateRef } from "vue";
import CardPage from "~/components/Common/CardPage.vue";
import DataTable, { DataTableField } from "~/components/Common/DataTable.vue";
import { useDialog } from "~/components/Common/Dialogs/useDialog.ts";
import { useNotify } from "~/components/Common/Toasts/useNotify.ts";
import PlaylistSourceBadge from "~/components/Stations/Common/PlaylistSourceBadge.vue";
import QueueLogsModal from "~/components/Stations/Queue/LogsModal.vue";
import {
    ApiNowPlayingStationQueue,
    ApiStationQueueDetailed,
    ApiStatus,
} from "~/entities/ApiInterfaces.ts";
import { QueryKeys, queryKeyWithStation } from "~/entities/Queries.ts";
import { useApiItemProvider } from "~/functions/dataTable/useApiItemProvider.ts";
import { useApiRouter } from "~/functions/useApiRouter.ts";
import useConfirmAndDelete from "~/functions/useConfirmAndDelete";
import useStationDateTimeFormatter from "~/functions/useStationDateTimeFormatter.ts";
import { useAxios } from "~/vendor/axios";
import { useTranslate } from "~/vendor/gettext";
import IconIcRemove from "~icons/ic/baseline-remove";

const { getStationApiUrl } = useApiRouter();
const listUrl = getStationApiUrl("/queue");
const clearUrl = getStationApiUrl("/queue/clear");

const { $gettext } = useTranslate();

type Row = Required<ApiNowPlayingStationQueue & ApiStationQueueDetailed>;

const fields: DataTableField<Row>[] = [
    { key: "actions", label: $gettext("Actions"), sortable: false },
    {
        key: "song_title",
        isRowHeader: true,
        label: $gettext("Song Title"),
        sortable: false,
    },
    {
        key: "played_at",
        label: $gettext("Expected to Play at"),
        sortable: false,
    },
    { key: "source", label: $gettext("Source"), sortable: false },
];

const listItemProvider = useApiItemProvider(
    listUrl,
    queryKeyWithStation([QueryKeys.StationQueue]),
    {
        refetchInterval: 30000,
    },
);

const relist = () => {
    void listItemProvider.refresh();
};

const { formatTimestampAsTime, formatTimestampAsRelative } =
    useStationDateTimeFormatter();

const $logsModal = useTemplateRef("$logsModal");

const doShowLogs = (logs: string[]) => {
    $logsModal.value?.show(logs);
};

const { doDelete } = useConfirmAndDelete($gettext("Delete Queue Item?"), () =>
    relist(),
);

const { confirmDelete } = useDialog();
const { notifySuccess } = useNotify();
const { axios } = useAxios();

const doClear = async () => {
    const { value } = await confirmDelete({
        title: $gettext("Clear Upcoming Song Queue?"),
        confirmButtonText: $gettext("Clear"),
    });

    if (value) {
        const { data } = await axios.post<ApiStatus>(clearUrl.value);

        notifySuccess(data.message);
        relist();
    }
};
</script>
