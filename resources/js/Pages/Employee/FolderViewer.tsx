import { useEffect, useRef, useState } from "react";
import axios from "axios";
import { Link, router, usePage } from "@inertiajs/react";
import { cn } from "@/lib/utils";
import {
    ArrowLeft,
    ArrowRight,
    ChevronLeft,
    CheckCircle2,
    PlayCircle,
    Lock,
} from "lucide-react";
import { Button } from "@/components/ui/button";

interface Slide {
    id: number;
    type: "image" | "video";
    file_url: string;
    order: number;
    topic_id: number;
    topic_name: string;
}

interface Folder {
    id: number;
    slug: string;
    name: string;
}

interface Props {
    folder: Folder;
    slides: Slide[];
    isCompleted: boolean;
    viewedSlideIds: number[];
}

export default function FolderViewer({
    folder,
    slides,
    isCompleted,
    viewedSlideIds,
}: Props) {
    const { errors } = usePage().props as {
        errors?: Record<string, string>;
    };

    const serverViewed = new Set<number>(viewedSlideIds);
    const firstUnviewedIndex = slides.findIndex((s) => !serverViewed.has(s.id));
    const allViewed = slides.length > 0 && firstUnviewedIndex === -1;
    const resumeIndex =
        isCompleted || allViewed
            ? Math.max(slides.length - 1, 0)
            : firstUnviewedIndex;

    const [currentIndex, setCurrentIndex] = useState(
        isCompleted ? 0 : resumeIndex,
    );
    const [reachedEnd, setReachedEnd] = useState(isCompleted || allViewed);
    const [completing, setCompleting] = useState(false);
    const [highestViewedIndex, setHighestViewedIndex] = useState(resumeIndex);
    const [watchedVideoIds, setWatchedVideoIds] = useState<Set<number>>(
        () =>
            new Set(
                slides
                    .filter(
                        (s) =>
                            s.type === "video" &&
                            (isCompleted || serverViewed.has(s.id)),
                    )
                    .map((s) => s.id),
            ),
    );

    const reportedIds = useRef<Set<number>>(new Set(viewedSlideIds));
    const reportQueue = useRef<Promise<unknown>>(Promise.resolve());

    function reportSlideViewed(slideId: number) {
        if (isCompleted) return;
        const index = slides.findIndex((s) => s.id === slideId);

        reportQueue.current = reportQueue.current
            .then(async () => {
                for (const slide of slides.slice(0, index + 1)) {
                    if (reportedIds.current.has(slide.id)) continue;
                    await axios.post(`/orientation/slides/${slide.id}/viewed`);
                    reportedIds.current.add(slide.id);
                }
            })
            .catch((err) => {
                console.error(
                    "Slide view failed:",
                    err.response?.status,
                    err.response?.data?.message,
                );
            });
    }

    const currentSlide = slides[currentIndex];
    const previousSlide = currentIndex > 0 ? slides[currentIndex - 1] : null;
    const isFirst = currentIndex === 0;
    const isLast = currentIndex === slides.length - 1;
    const isNewTopic =
        !previousSlide || previousSlide.topic_id !== currentSlide?.topic_id;
    const progress = slides.length
        ? ((currentIndex + 1) / slides.length) * 100
        : 0;

    const currentVideoBlocking =
        currentSlide?.type === "video" && !watchedVideoIds.has(currentSlide.id);

    function handleVideoEnded(slideId: number) {
        setWatchedVideoIds((prev) => new Set(prev).add(slideId));
        reportSlideViewed(slideId);
    }

    useEffect(() => {
        if (currentSlide && currentSlide.type === "image") {
            reportSlideViewed(currentSlide.id);
        }
    }, [currentSlide?.id]);

    function goToIndex(index: number) {
        if (index > highestViewedIndex) return;
        setCurrentIndex(index);
    }

    function goNext() {
        if (currentVideoBlocking) return;

        if (isLast) {
            setReachedEnd(true);
            return;
        }

        const nextIndex = currentIndex + 1;
        setCurrentIndex(nextIndex);
        setHighestViewedIndex((prev) => Math.max(prev, nextIndex));
    }

    function goPrev() {
        if (!isFirst) setCurrentIndex((prev) => prev - 1);
    }

    async function handleComplete() {
        setCompleting(true);

        await reportQueue.current;

        router.post(
            `/orientation/folders/${folder.id}/complete`,
            {},
            { onFinish: () => setCompleting(false) },
        );
    }

    if (slides.length === 0) {
        return (
            <div className="flex min-h-screen w-full flex-col items-center justify-center gap-4 bg-background text-center">
                <p className="text-sm text-muted-foreground">
                    This module has no slides yet. Please contact your
                    administrator.
                </p>
                <Link href="/orientation/folders">
                    <Button variant="outline">
                        <ArrowLeft className="mr-2 h-4 w-4" />
                        Back to modules
                    </Button>
                </Link>
            </div>
        );
    }

    return (
        <div className="flex h-screen w-full flex-col overflow-hidden">
            {/* Top bar */}
            <div className="flex shrink-0 items-center justify-between border-b px-4 py-3 lg:px-6">
                <Link
                    href="/orientation/folders"
                    className="inline-flex items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground"
                >
                    <ChevronLeft className="h-4 w-4" />
                    <span>Modules</span>
                </Link>
            </div>

            <div className="shrink-0 border-b bg-background px-4 py-3">
                <div className="flex items-center justify-between gap-3">
                    <div className="min-w-0">
                        <p className="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">
                            Topic
                        </p>

                        <h1 className="text-sm lg:text-lg font-semibold">
                            {currentSlide.topic_name}
                        </h1>
                    </div>

                    <span className="shrink-0 text-xs text-muted-foreground">
                        {currentIndex + 1}/{slides.length}
                    </span>
                </div>
            </div>

            {/* Progress bar */}
            <div className="h-1 w-full shrink-0 bg-muted">
                <div
                    className="h-1 bg-primary transition-all duration-300"
                    style={{ width: `${progress}%` }}
                />
            </div>

            {/* Slide media */}
            <div className="flex flex-1 overflow-hidden bg-muted-foreground/10">
                <div className="hidden w-72 shrink-0 border-r bg-background lg:flex lg:flex-col">
                    <div className="flex-1 space-y-3 overflow-y-auto p-4">
                        {slides.map((slide, index) => {
                            const locked = index > highestViewedIndex;
                            const isNewTopicInList =
                                index === 0 ||
                                slides[index - 1].topic_id !== slide.topic_id;

                            return (
                                <div key={slide.id}>
                                    {isNewTopicInList && (
                                        <p
                                            className={cn(
                                                "mb-2 truncate px-1 text-xs font-semibold uppercase tracking-wide",
                                                index !== 0 && "mt-4",
                                                "text-muted-foreground",
                                            )}
                                        >
                                            {slide.topic_name}
                                        </p>
                                    )}
                                    <button
                                        onClick={() => goToIndex(index)}
                                        disabled={locked}
                                        className={cn(
                                            "group w-full overflow-hidden rounded-xl border bg-background p-2 text-left transition-all duration-300",
                                            currentIndex === index
                                                ? "scale-[1.03] border-primary shadow-md ring-2 ring-primary/20"
                                                : locked
                                                  ? "cursor-not-allowed opacity-40"
                                                  : "hover:scale-[1.01] hover:border-primary/40 hover:shadow-md",
                                        )}
                                    >
                                        <div className="relative overflow-hidden rounded-lg border">
                                            {slide.type === "video" ? (
                                                <video
                                                    src={slide.file_url}
                                                    className="aspect-video w-full object-cover"
                                                />
                                            ) : (
                                                <img
                                                    src={slide.file_url}
                                                    className="aspect-video w-full rounded-lg object-cover"
                                                />
                                            )}
                                            {locked && (
                                                <div className="absolute inset-0 flex items-center justify-center bg-background/60">
                                                    <Lock className="h-4 w-4 text-muted-foreground" />
                                                </div>
                                            )}
                                        </div>
                                        <div className="mt-2 flex items-center justify-between">
                                            <span className="text-xs font-medium">
                                                Slide {index + 1}
                                            </span>

                                            {slide.type === "video" &&
                                                !locked && (
                                                    <PlayCircle className="h-3.5 w-3.5" />
                                                )}
                                        </div>
                                    </button>
                                </div>
                            );
                        })}
                    </div>
                </div>

                <div className="flex flex-1 flex-col items-center justify-center p-4 lg:p-6">
                    <div className="flex h-full w-full max-w-6xl items-center justify-center rounded-2xl border bg-background p-3 shadow-md sm:p-4 lg:rounded-3xl lg:p-6">
                        {currentSlide.type === "video" ? (
                            <video
                                key={currentSlide.id}
                                src={currentSlide.file_url}
                                className="max-h-[55vh] max-w-full rounded-xl object-contain sm:max-h-[60vh] lg:max-h-[65vh]"
                                controls
                                controlsList="nodownload"
                                autoPlay
                                onEnded={() => {
                                    handleVideoEnded(currentSlide.id);
                                    if (isLast) setReachedEnd(true);
                                }}
                            />
                        ) : (
                            <img
                                key={currentSlide.id}
                                src={currentSlide.file_url}
                                alt={`Slide ${currentIndex + 1}`}
                                className="max-h-[55vh] max-w-full rounded-xl object-contain transition-all duration-300 animate-in fade-in zoom-in-95 sm:max-h-[60vh] lg:max-h-[65vh]"
                            />
                        )}
                    </div>

                    <div className="mt-6 flex w-full max-w-7xl shrink-0 items-center justify-between gap-4">
                        <Button
                            variant="outline"
                            onClick={goPrev}
                            disabled={isFirst}
                            className="disabled:opacity-30"
                        >
                            <ArrowLeft className="mr-2 h-4 w-4" />
                            Previous
                        </Button>

                        <div className="flex flex-col items-end gap-1.5">
                            {isLast ? (
                                reachedEnd ? (
                                    <Button
                                        onClick={handleComplete}
                                        disabled={completing}
                                        className="bg-emerald-600 hover:bg-emerald-500"
                                    >
                                        <CheckCircle2 className="mr-2 h-4 w-4" />
                                        {completing
                                            ? "Completing..."
                                            : "Complete Module"}
                                    </Button>
                                ) : (
                                    <Button
                                        onClick={goNext}
                                        disabled={currentVideoBlocking}
                                        className="disabled:opacity-40"
                                    >
                                        Finish Viewing
                                        <ArrowRight className="ml-2 h-4 w-4" />
                                    </Button>
                                )
                            ) : (
                                <Button
                                    variant="outline"
                                    onClick={goNext}
                                    disabled={currentVideoBlocking}
                                    className="disabled:opacity-40"
                                >
                                    Next
                                    <ArrowRight className="ml-2 h-4 w-4" />
                                </Button>
                            )}

                            {currentVideoBlocking && (
                                <p className="text-xs text-muted-foreground">
                                    Finish watching the video to continue
                                </p>
                            )}

                            {(errors?.error || errors?.folder) && (
                                <p className="text-xs text-destructive">
                                    {errors.error ?? errors.folder}
                                </p>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
