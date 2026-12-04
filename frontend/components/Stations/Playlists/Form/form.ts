import { between, required, requiredIf } from "@regle/rules";
import { defineStore } from "pinia";
import {
    PlaylistOrders,
    PlaylistRemoteTypes,
    PlaylistSources,
    PlaylistTypes,
    StationPlaylist,
} from "~/entities/ApiInterfaces.ts";
import { useResettableRef } from "~/functions/useResettableRef.ts";
import { isValidRemoteUrl, useAppScopedRegle } from "~/vendor/regle.ts";

export type StationPlaylistsRecord = Required<
    Omit<StationPlaylist, "id" | "podcasts" | "playlists">
>;

export const useStationsPlaylistsForm = defineStore(
    "form-stations-playlists",
    () => {
        const { record: form, reset } =
            useResettableRef<StationPlaylistsRecord>({
                name: "",
                description: "",
                is_enabled: true,
                include_in_on_demand: false,
                weight: 3,
                type: PlaylistTypes.Standard,
                source: PlaylistSources.Songs,
                order: PlaylistOrders.Shuffle,
                remote_url: null,
                remote_type: PlaylistRemoteTypes.Stream,
                remote_play_minutes: 15,
                is_jingle: false,
                play_per_songs: 0,
                play_per_minutes: 0,
                play_per_hour_minute: 0,
                include_in_requests: true,
                avoid_duplicates: true,
                preserve_queue_on_restart: false,
                backend_options: [],
                schedule_items: [],
            });

        const { r$ } = useAppScopedRegle(
            form,
            {
                name: { required },
                remote_url: {
                    required: requiredIf(() => {
                        return form.value.source === PlaylistSources.RemoteUrl;
                    }),
                    isValidRemoteUrl: isValidRemoteUrl,
                },
                remote_play_minutes: {
                    between: between(1, 1440),
                },
            },
            {
                namespace: "stations-playlists",
                validationGroups: (fields) => ({
                    basicInfoTab: [
                        fields.name,
                        fields.is_enabled,
                        fields.include_in_on_demand,
                        fields.weight,
                        fields.type,
                        fields.source,
                        fields.order,
                        fields.remote_url,
                        fields.remote_type,
                        fields.remote_play_minutes,
                        fields.is_jingle,
                        fields.play_per_songs,
                        fields.play_per_minutes,
                        fields.play_per_hour_minute,
                        fields.include_in_requests,
                        fields.avoid_duplicates,
                        fields.preserve_queue_on_restart,
                    ],
                    advancedTab: [fields.backend_options.$self],
                }),
            },
        );

        const $reset = () => {
            reset();
            r$.$reset();
        };

        return {
            form,
            r$,
            $reset,
        };
    },
);
